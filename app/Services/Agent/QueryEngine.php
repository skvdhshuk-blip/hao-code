<?php

namespace HaoCode\Services\Agent;

use HaoCode\Services\Api\LlmProvider;
use HaoCode\Services\Cost\CostTracker;
use HaoCode\Services\Cost\UsageAccumulator;
use HaoCode\Services\Run\RunEventPhase;
use HaoCode\Services\Run\RunJournal;
use HaoCode\Services\Run\RunStatus;
use HaoCode\Services\Settings\SettingsManager;
use HaoCode\Services\Telemetry\PhoenixTracer;
use HaoCode\Services\Telemetry\RunTraceContext;
use HaoCode\Tools\ToolRegistry;

class QueryEngine
{
    public function __construct(
        private readonly LlmProvider $streamingClient,
        private readonly ToolRegistry $toolRegistry,
        private readonly ?PhoenixTracer $tracer = null,
        private readonly ?SettingsManager $settings = null,
        private readonly ?CostTracker $costTracker = null,
        private readonly ?RunJournal $runJournal = null,
        private readonly ?UsageAccumulator $usageAccumulator = null,
        private readonly ?string $agentId = null,
    ) {}

    /**
     * Execute a query against the configured LLM provider with streaming.
     */
    public function query(
        array $systemPrompt,
        array $messages,
        ?callable $onTextDelta = null,
        ?callable $onToolBlockComplete = null,
        ?callable $onThinkingDelta = null,
        ?callable $shouldAbort = null,
        ?array $toolsOverride = null,
        ?array $telemetrySystemPrompt = null,
        ?array $telemetryMessages = null,
    ): StreamProcessor {
        if ($this->settings !== null) {
            $this->settings->assertRuntimeConfigurationSupported();
            $resolvedProvider = $this->settings->resolveProviderConfig();
            $this->costTracker?->setProviderContext(
                $resolvedProvider->providerType,
                $resolvedProvider->model,
            );
        }

        $tools = $toolsOverride ?? $this->toolRegistry->toApiTools();
        $callStartedAt = microtime(true);
        $firstOutputAt = null;
        $processor = new StreamProcessor();
        $modelAttemptId = 'model_'.bin2hex(random_bytes(12));
        $requestedEvent = $this->runJournal?->record(
            RunEventPhase::Model,
            'model.requested',
            [
                'attempt_id' => $modelAttemptId,
                'provider' => $this->settings?->getProviderType(),
                'model' => $this->settings?->getModel(),
                'message_count' => count($messages),
                'tool_count' => count($tools),
            ],
            ($this->runJournal?->invocationId() ?? 'invocation').':'.$modelAttemptId.':requested',
        );

        if ($onToolBlockComplete) {
            $processor->setOnToolBlockComplete($onToolBlockComplete);
        }
        if ($onThinkingDelta) {
            $processor->setOnThinkingDelta($onThinkingDelta);
        }

        $llmSpan = $this->tracer?->startSpan(
            name: 'llm.chat',
            openInferenceKind: PhoenixTracer::KIND_LLM,
            attributes: array_merge($this->buildLlmSpanAttributes(
                $telemetrySystemPrompt ?? $systemPrompt,
                $telemetryMessages ?? $messages,
                $tools,
            ), RunTraceContext::attributes($this->runJournal, $requestedEvent?->eventId)),
        );
        $llmScope = $llmSpan?->activate();

        try {
            foreach ($this->streamingClient->streamMessages(
                systemPrompt: $systemPrompt,
                messages: $messages,
                tools: $tools,
                shouldAbort: $shouldAbort,
            ) as $event) {
                if ($firstOutputAt === null
                    && in_array($event->type, ['content_block_start', 'content_block_delta'], true)) {
                    $firstOutputAt = microtime(true);
                }
                $processor->processEvent($event);

                if ($onTextDelta && $event->type === 'content_block_start') {
                    $block = $event->data['content_block'] ?? [];
                    if (($block['type'] ?? '') === 'text'
                        && is_string($block['text'] ?? null)
                        && $block['text'] !== '') {
                        $onTextDelta($block['text']);
                    }
                } elseif ($onTextDelta && $event->type === 'content_block_delta') {
                    $delta = $event->data['delta'] ?? [];
                    if (($delta['type'] ?? '') === 'text_delta' && isset($delta['text'])) {
                        $onTextDelta($delta['text']);
                    }
                }
            }

            if ($llmSpan !== null) {
                $this->annotateLlmSpanWithResult($llmSpan, $processor);
            }
            if ($this->runJournal !== null) {
                $completedEvent = $this->runJournal->record(
                    RunEventPhase::Model,
                    'model.completed',
                    [
                        'attempt_id' => $modelAttemptId,
                        'message' => $processor->toAssistantMessage(),
                        'text' => $processor->getAccumulatedText(),
                        'usage' => $this->runEventUsage($processor->getUsage()),
                        'model' => $processor->getModel(),
                        'stop_reason' => $processor->getStopReason(),
                    ],
                    ($this->runJournal->invocationId() ?? 'invocation').':'.$modelAttemptId.':completed',
                    $requestedEvent?->eventId,
                );
                $this->runJournal->checkpoint($completedEvent, RunStatus::Running, [
                    'model_attempt_id' => $modelAttemptId,
                    'stop_reason' => $processor->getStopReason(),
                ]);
            }

            $this->recordModelCall($processor, $callStartedAt, $firstOutputAt);

            return $processor;
        } catch (\Throwable $e) {
            // An interrupted stream never returns its processor to the loop.
            // Preserve any reported usage, including when a host callback failed.
            $this->recordModelCall($processor, $callStartedAt, $firstOutputAt, $e);
            if ($processor->getUsage() !== []) {
                $this->costTracker?->recordResponse($processor->getUsage(), $processor->getModel());
            }
            if ($this->runJournal !== null) {
                $failedEvent = $this->runJournal->record(
                    RunEventPhase::Model,
                    'model.failed',
                    [
                        'attempt_id' => $modelAttemptId,
                        'usage' => $this->runEventUsage($processor->getUsage()),
                        'error_class' => $e::class,
                        'error' => $e->getMessage(),
                    ],
                    ($this->runJournal->invocationId() ?? 'invocation').':'.$modelAttemptId.':failed',
                    $requestedEvent?->eventId,
                );
                $this->runJournal->checkpoint($failedEvent, RunStatus::Failed, [
                    'model_attempt_id' => $modelAttemptId,
                ]);
            }
            $this->tracer?->recordException($llmSpan, $e);
            throw $e;
        } finally {
            $llmScope?->detach();
            $llmSpan?->end();
        }
    }

    private function recordModelCall(
        StreamProcessor $processor,
        float $startedAt,
        ?float $firstOutputAt,
        ?\Throwable $error = null,
    ): void {
        if ($this->usageAccumulator === null) {
            return;
        }

        $endedAt = microtime(true);
        $firstOutputAt ??= $endedAt;
        $usage = UsageAccumulator::normalize($processor->getUsage());
        $call = [
            'model' => $processor->getModel() ?? $this->settings?->getModel(),
            'agent_id' => $this->agentId,
            'input_tokens' => $usage['input_tokens'],
            'output_tokens' => $usage['output_tokens'],
            'cache_read_tokens' => $usage['cache_read_input_tokens'],
            'cache_creation_tokens' => $usage['cache_creation_input_tokens'],
            'context_input_tokens' => $usage['context_input_tokens'],
            'context_window' => $this->settings?->getContextWindow(),
            'wait_ms' => max(0, (int) round(($firstOutputAt - $startedAt) * 1000)),
            'output_ms' => max(0, (int) round(($endedAt - $firstOutputAt) * 1000)),
            'total_ms' => max(0, (int) round(($endedAt - $startedAt) * 1000)),
            'tool_calls' => count($processor->getIndexedToolCalls()),
            'stop_reason' => $processor->getStopReason(),
        ];
        if ($error !== null) {
            $call['error'] = $error->getMessage();
        }
        $this->usageAccumulator->addModelCall($call);
    }

    /** @return array{input_tokens: int, output_tokens: int, cache_creation_tokens: int, cache_read_tokens: int} */
    private function runEventUsage(array $usage): array
    {
        $usage = UsageAccumulator::normalize($usage);
        return [
            'input_tokens' => $usage['context_input_tokens'],
            'output_tokens' => $usage['output_tokens'],
            'cache_creation_tokens' => $usage['cache_creation_input_tokens'],
            'cache_read_tokens' => $usage['cache_read_input_tokens'],
        ];
    }

    /**
     * @return array<string, scalar|array|null>
     */
    private function buildLlmSpanAttributes(array $systemPrompt, array $messages, array $tools): array
    {
        $redact = $this->tracer?->shouldRedactMessages() ?? false;

        $attributes = [
            'llm.model_name' => $this->settings?->getModel() ?? 'unknown',
            'llm.provider' => $this->settings?->getProviderType() ?? 'anthropic',
            'llm.system' => $redact ? '[redacted]' : $this->flattenSystemPrompt($systemPrompt),
            'llm.input_messages_count' => count($messages),
            'llm.tools_count' => count($tools),
        ];

        foreach (array_slice($messages, -10) as $index => $message) {
            $role = (string) ($message['role'] ?? 'unknown');
            $content = $redact ? '[redacted]' : $this->flattenMessageContent($message['content'] ?? '');
            $attributes["llm.input_messages.{$index}.message.role"] = $role;
            $attributes["llm.input_messages.{$index}.message.content"] = $content;
        }

        if ($tools !== []) {
            $names = array_map(static fn (array $t): string => (string) ($t['name'] ?? ''), $tools);
            $attributes['llm.tools.names'] = array_values(array_filter($names, static fn (string $n): bool => $n !== ''));
        }

        return $attributes;
    }

    /**
     * Pull token usage and output text from the finished StreamProcessor and
     * stick it on the LLM span.
     */
    private function annotateLlmSpanWithResult(\OpenTelemetry\API\Trace\SpanInterface $span, StreamProcessor $processor): void
    {
        // Every attribute goes through PhoenixTracer::setAttribute so the
        // redaction pipeline applies to post-creation writes too. The
        // previous direct setAttribute calls bypassed that pipeline —
        // output.value and tool-call arguments leaked even with
        // redact_messages=true.
        $tr = $this->tracer;

        // The response's model is authoritative — it reflects what the
        // provider actually served, including cases where SDK overrides
        // make the container SettingsManager's view of "current model"
        // stale or wrong (e.g. SDK path with bypassed settings).
        $responseModel = $processor->getModel();
        if ($responseModel !== null && $responseModel !== '') {
            $tr?->setAttribute($span, 'llm.model_name', $responseModel);
        }

        $usage = $processor->getUsage();
        $input = (int) ($usage['context_input_tokens'] ?? $usage['input_tokens'] ?? 0);
        $output = (int) ($usage['output_tokens'] ?? 0);
        $tr?->setAttribute($span, 'llm.token_count.prompt', $input);
        $tr?->setAttribute($span, 'llm.token_count.completion', $output);
        $tr?->setAttribute($span, 'llm.token_count.total', $input + $output);

        if ($processor->getStopReason() !== null) {
            $tr?->setAttribute($span, 'llm.stop_reason', $processor->getStopReason());
        }

        $tr?->setAttribute($span, 'output.value', $processor->getAccumulatedText());

        $toolBlocks = $processor->getToolUseBlocks();
        if ($toolBlocks !== []) {
            $tr?->setAttribute($span, 'llm.output_tool_calls_count', count($toolBlocks));
            foreach (array_slice($toolBlocks, 0, 10) as $index => $block) {
                $tr?->setAttribute(
                    $span,
                    "llm.output_messages.{$index}.message.tool_calls.0.tool_call.function.name",
                    (string) ($block['name'] ?? ''),
                );
                $tr?->setAttribute(
                    $span,
                    "llm.output_messages.{$index}.message.tool_calls.0.tool_call.function.arguments",
                    json_encode($block['input'] ?? [], JSON_UNESCAPED_UNICODE) ?: '',
                );
            }
        }
    }

    private function flattenSystemPrompt(array $systemPrompt): string
    {
        $parts = [];
        foreach ($systemPrompt as $block) {
            if (is_array($block) && ($block['type'] ?? 'text') === 'text' && is_string($block['text'] ?? null)) {
                $parts[] = $block['text'];
            }
        }

        return $this->truncate(implode("\n\n", $parts));
    }

    private function flattenMessageContent(mixed $content): string
    {
        if (is_string($content)) {
            return $this->truncate($content);
        }
        if (! is_array($content)) {
            return '';
        }

        $parts = [];
        foreach ($content as $block) {
            if (! is_array($block)) {
                continue;
            }
            $type = $block['type'] ?? '';
            if ($type === 'text' && is_string($block['text'] ?? null)) {
                $parts[] = $block['text'];
            } elseif ($type === 'tool_result') {
                $inner = $block['content'] ?? '';
                $parts[] = '[tool_result id='.($block['tool_use_id'] ?? '?').']' . (is_string($inner) ? ' ' . $inner : '');
            } elseif ($type === 'tool_use') {
                $parts[] = '[tool_use name='.($block['name'] ?? '?').']';
            } elseif ($type === 'image') {
                $parts[] = '[image]';
            }
        }

        return $this->truncate(implode("\n", $parts));
    }

    private function truncate(string $text, int $max = 8000): string
    {
        if (mb_strlen($text) <= $max) {
            return $text;
        }

        return mb_substr($text, 0, $max) . '… (truncated)';
    }
}
