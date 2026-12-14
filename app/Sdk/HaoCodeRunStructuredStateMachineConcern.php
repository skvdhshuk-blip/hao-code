<?php

namespace HaoCode\Sdk;

use HaoCode\Contracts\RunTerminationReason;
use HaoCode\Services\Agent\AgentInvocation;
use HaoCode\Services\Agent\AgentLoopFactory;
use HaoCode\Services\Agent\HumanInterruptCoordinator;
use HaoCode\Services\Api\StreamingClient;
use HaoCode\Services\Cost\BudgetLedger;
use HaoCode\Services\Session\SessionManager;
use HaoCode\Services\Settings\SettingsManager;

trait HaoCodeRunStructuredStateMachineConcern
{

    /**
     * Shared parse → validate → correct-JSON retry loop for structured output.
     *
     * @param  list<string|array<string, mixed>>  $initialImages
     * @internal
     */
    private static function runStructuredStateMachine(
        Conversation $conversation,
        array $schema,
        int $maxRetries,
        ?string $initialPrompt = null,
        array $initialImages = [],
        ?QueryResult $seedResult = null,
    ): StructuredResult {
        $attempt = 0;
        $lastValidationErrors = [];
        $queryResult = $seedResult;
        $previousCalls = [];

        while (true) {
            if ($queryResult === null) {
                if ($attempt === 0) {
                    if ($initialPrompt === null || $initialPrompt === '') {
                        throw new \InvalidArgumentException('Structured state machine requires an initial prompt or seed result.');
                    }
                    $promptForAttempt = $initialPrompt;
                    $images = $initialImages;
                } else {
                    $promptForAttempt = self::buildStructuredCorrectionPrompt($schema, $lastValidationErrors);
                    $images = [];
                }
                // Initial turn may use tools; correction turns must not re-execute side effects.
                if ($attempt === 0) {
                    $queryResult = $conversation->send($promptForAttempt, $images);
                } else {
                    $queryResult = $conversation->sendWithoutTools($promptForAttempt);
                }
            }

            // send() reports per-operation calls but cumulative usage. The
            // public structured operation includes each correction request.
            if ($previousCalls !== []) {
                $queryResult = new QueryResult(...array_replace(get_object_vars($queryResult), [
                    'calls' => [...$previousCalls, ...$queryResult->calls],
                ]));
            }
            try {
                return self::parseStructuredResult($queryResult, $schema, $attempt + 1);
            } catch (StructuredResultValidationException $e) {
                if ($attempt >= $maxRetries || in_array($queryResult->terminationReason, [
                    RunTerminationReason::BudgetExhausted, RunTerminationReason::Cancelled, RunTerminationReason::PlanReady,
                ], true)) {
                    throw $e;
                }
                $lastValidationErrors = $e->validationErrors;
                $previousCalls = $queryResult->calls;
            }
            $attempt++;
            $queryResult = null;
        }
    }

    /**
     * @return non-empty-string
     */
    private static function structuredJsonRootLabel(array $schema): string
    {
        return match ($schema['type'] ?? null) {
            'array' => 'JSON array',
            'object' => 'JSON object',
            default => 'JSON value',
        };
    }

    private static function buildStructuredBasePrompt(string $prompt, array $schema): string
    {
        $schemaJson = json_encode($schema, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
        $root = self::structuredJsonRootLabel($schema);

        return $prompt."\n\n".
            "Submit your final answer by calling the SubmitStructuredResult tool exactly once. ".
            "Its arguments are the answer itself; do not write the answer as prose or markdown. ".
            "If you cannot call tools, respond with ONLY a valid {$root} matching this schema. ".
            "No markdown fences, no explanation, no extra text.\n\n".
            "Schema:\n".$schemaJson;
    }

    /**
     * @param  list<string>  $errors
     */
    private static function buildStructuredCorrectionPrompt(array $schema, array $errors): string
    {
        $schemaJson = json_encode($schema, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
        $root = self::structuredJsonRootLabel($schema);

        return "Your previous response was not acceptable. ".
            "Do not call tools again except SubmitStructuredResult — ".
            "previous tools may already have executed; do not repeat completed side effects.\n".
            "Call SubmitStructuredResult with the corrected {$root} matching this schema. ".
            "If you cannot call tools, reply with ONLY the corrected {$root} ".
            "(no markdown fences, no explanation):\n".
            implode("\n", $errors).
            "\n\nSchema:\n".$schemaJson;
    }

    private static function parseStructuredResult(QueryResult $queryResult, array $schema, int $attempt): StructuredResult
    {
        $text = trim($queryResult->text);
        if (str_starts_with($text, '```')) {
            $text = preg_replace('/^```(?:json)?\s*\n?/', '', $text) ?? $text;
            $text = preg_replace('/\n?```\s*$/', '', $text) ?? $text;
        }

        // An associative decode loses the distinction between {} and [].
        $phase = 'JSON parsing';
        try {
            $decoded = json_decode($text, false, 512, JSON_THROW_ON_ERROR);
            if (! is_array($decoded) && ! $decoded instanceof \stdClass) {
                $errors = ['JSON root must be an object or array, got '.get_debug_type($decoded)];
            } else {
                $phase = 'schema validation';
                $errors = self::validateAgainstSchema($decoded, $schema);
                if ($errors === []) {
                    return StructuredResult::fromJson($text, $queryResult);
                }
            }
        } catch (\JsonException $e) {
            $errors = ['JSON syntax error: '.$e->getMessage()];
        }

        throw new StructuredResultValidationException(
            "Structured response failed {$phase} after {$attempt} attempt(s). Violations: ".implode('; ', $errors),
            $queryResult->text,
            $errors,
        );
    }

    /**
     * Compile the schema once so broken caller schemas fail before model spend.
     *
     * @return list<string>
     */
    private static function validateSchemaIsUsable(array $schema): array
    {
        $rootType = $schema['type'] ?? null;
        if (is_string($rootType) && ! in_array($rootType, ['object', 'array'], true)) {
            return [
                'StructuredResult only supports object or array JSON roots; '
                ."got type '{$rootType}'. Rejecting before model spend.",
            ];
        }
        if (is_array($rootType)) {
            $allowed = array_values(array_intersect($rootType, ['object', 'array']));
            if ($allowed === []) {
                return [
                    'StructuredResult only supports object or array JSON roots; '
                    .'schema type union has neither.',
                ];
            }
        }

        try {
            $schemaObj = json_decode((string) json_encode($schema, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
            \Swaggest\JsonSchema\Schema::import(
                $schemaObj,
                self::safeJsonSchemaContext(),
            );

            return [];
        } catch (\Throwable $e) {
            return ['Schema validation setup failed: '.$e->getMessage()];
        }
    }

    /**
     * Validate the decoded structured response against the JSON Schema.
     *
     * Returns a list of human-readable error strings (empty when valid). Each
     * error includes the JSON-pointer path produced by the validator so the
     * retry prompt can point the model at the offending field.
     *
     * @return list<string>
     */
    private static function validateAgainstSchema(array|\stdClass $data, array $schema): array
    {
        try {
            $schemaObj = json_decode((string) json_encode($schema, JSON_UNESCAPED_SLASHES));
            \Swaggest\JsonSchema\Schema::import(
                $schemaObj,
                self::safeJsonSchemaContext(),
            )->in($data, self::safeJsonSchemaContext());

            return [];
        } catch (\Swaggest\JsonSchema\InvalidValue $e) {
            return [trim($e->getMessage())];
        } catch (\Throwable $e) {
            // Schema itself was malformed (e.g. unsupported draft) — surface
            // as a single validation error so the caller can diagnose.
            return ['Schema validation setup failed: '.$e->getMessage()];
        }
    }

    /**
     * Keep JSON Schema validation self-contained. Swaggest otherwise installs
     * a BasicFetcher that performs file_get_contents() on arbitrary $ref URLs
     * with TLS verification disabled.
     */
    private static function safeJsonSchemaContext(): \Swaggest\JsonSchema\Context
    {
        return new \Swaggest\JsonSchema\Context(
            new \HaoCode\Support\JsonSchema\DenyRemoteRefProvider,
        );
    }

    private static function queryWithBudgetLedger(
        string $prompt,
        HaoCodeConfig $config,
        BudgetLedger $budgetLedger,
    ): QueryResult {
        $run = self::createRun($config, $budgetLedger);
        $loop = $run->loop;
        $userInput = $config->images !== []
            ? ImageContentBlock::buildUserContent($prompt, $config->images, $config->cwd)
            : $prompt;

        try {
            $result = (new AgentInvocation(
                input: $userInput,
                onTextDelta: $config->onText,
                onToolStart: $config->onToolStart,
                onToolComplete: $config->onToolComplete,
                onTurnStart: $config->onTurnStart,
                onThinkingDelta: $config->onThinking,
            ))->invoke($loop);

            return new QueryResult(
                text: $result->text,
                usage: $result->usage,
                cost: $result->cost,
                sessionId: $config->ephemeral ? null : $result->sessionId,
                turnsUsed: $result->turnsUsed,
                terminationReason: $result->terminationReason,
                model: $loop->modelName(),
                contextWindow: $loop->contextWindow(),
                maxOutputTokens: $loop->maxOutputTokens(),
                calls: $loop->modelCalls(),
            );
        } finally {
            $run->close();
        }
    }

    private static function createRun(
        HaoCodeConfig $config,
        ?BudgetLedger $budgetLedger = null,
    ): SdkRun
    {
        /** @var AgentLoopFactory $factory */
        $factory = \HaoCode\Support\Runtime\SdkRuntime::app(AgentLoopFactory::class);

        return SdkRunFactory::create($config, $factory, budgetLedger: $budgetLedger);
    }

    /**
     * Build a standalone StreamingClient when SDK config overrides API settings.
     *
     * Returns null if no overrides are present (use container default).
     */
    private static function buildStreamingClient(
        HaoCodeConfig $config,
        ?SettingsManager $settings = null,
    ): ?StreamingClient {
        return SdkRunFactory::buildStreamingClient($config, $settings);
    }
}
