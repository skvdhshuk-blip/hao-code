<?php

declare(strict_types=1);

namespace HaoCode\Tools\Structured;

use HaoCode\Tools\BaseTool;
use HaoCode\Tools\ToolInputSchema;
use HaoCode\Tools\ToolResult;
use HaoCode\Tools\ToolUseContext;

/**
 * Terminal tool for structured output: the model submits its answer through
 * one tool call instead of writing raw JSON text.
 *
 * The host validates the submitted object against the caller's schema after
 * the run ends. A validation failure is corrected in the next turn, exactly
 * like a malformed JSON text answer, but the model never has to produce a
 * fenced or prose-wrapped JSON document.
 *
 * @internal
 */
final class SubmitStructuredResultTool extends BaseTool
{
    public const NAME = 'SubmitStructuredResult';

    /**
     * Tool parameters must be an object. A root array schema is carried as
     * {"items": <schema>} and unwrapped before validation.
     */
    private readonly bool $wrapsRootArray;

    public function __construct(private readonly array $schema)
    {
        $rootType = $schema['type'] ?? null;
        $this->wrapsRootArray = $rootType === 'array'
            || (is_array($rootType) && in_array('array', $rootType, true));
    }

    public function name(): string
    {
        return self::NAME;
    }

    public function description(): string
    {
        return 'Submit the final answer for this structured request. '
            .'Call this tool exactly once, after any investigation is complete. '
            .'Its arguments are the answer itself; do not write the answer as text or call other tools afterwards.';
    }

    public function inputSchema(): ToolInputSchema
    {
        return new ToolInputSchema($this->apiSchema(), decodedObject: true);
    }

    /**
     * The wire schema the model sees.
     *
     * @return array<string, mixed>
     */
    public function apiSchema(): array
    {
        if (! $this->wrapsRootArray) {
            return $this->schema;
        }

        return [
            'type' => 'object',
            'properties' => [
                'items' => $this->schema,
            ],
            'required' => ['items'],
            'additionalProperties' => false,
        ];
    }

    public function validateInput(array $input, ToolUseContext $context): ?string
    {
        if ($this->wrapsRootArray && ! array_key_exists('items', $input)) {
            return 'Missing "items": the answer schema is an array and must be submitted as {"items": [...]}.';
        }

        return null;
    }

    public function call(array $input, ToolUseContext $context): ToolResult
    {
        $answer = $this->wrapsRootArray ? ($input['items'] ?? null) : $input;
        if (! is_array($answer)) {
            return ToolResult::error(
                'Invalid structured answer: expected a JSON object'
                .($this->wrapsRootArray ? ' under "items"' : '').'.',
            );
        }

        $json = json_encode($this->wrapsRootArray ? $answer : (object) $answer, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if (! is_string($json)) {
            return ToolResult::error('Structured answer could not be encoded as JSON.');
        }

        $queue = $context->turnInjections;
        if ($queue === null) {
            // Direct tool invocation outside an AgentLoop: return the answer
            // so the caller can still use it.
            return ToolResult::success($json);
        }

        $queue->requestTermination('structured_result', $json);

        return ToolResult::success(
            'Structured answer received. The run ends now; the host validates it against the requested schema.',
        );
    }

    public function isReadOnly(array $input): bool
    {
        return true;
    }

    public function isConcurrencySafe(array $input): bool
    {
        // Termination is loop state; never run this in a forked tool process.
        return false;
    }

    public function maxResultSizeChars(): int
    {
        return 2_000;
    }
}
