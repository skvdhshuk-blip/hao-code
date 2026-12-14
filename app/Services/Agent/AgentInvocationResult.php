<?php

declare(strict_types=1);

namespace HaoCode\Services\Agent;

use HaoCode\Contracts\RunTerminationReason;
use HaoCode\Services\Run\RunStatus;
use HaoCode\Tools\ToolResult;

/** @internal */
final class AgentInvocationResult
{
    /**
     * @param array<string, int|bool|string> $usage
     * @param array<string, int> $localUsage
     */
    public function __construct(
        public readonly string $text,
        public readonly array $usage,
        public readonly array $localUsage,
        public readonly float $cost,
        public readonly float $localCost,
        public readonly ?string $sessionId,
        public readonly int $turnsUsed,
        public readonly RunStatus $status,
        public readonly RunTerminationReason $terminationReason,
    ) {}

    public function toToolResult(array $metadata = []): ToolResult
    {
        return self::childToolResult(
            $this->text,
            $this->terminationReason,
            $this->localUsage + ['cost' => $this->localCost] + $metadata,
        );
    }

    public static function childToolResult(string $text, RunTerminationReason $reason, array $metadata = []): ToolResult
    {
        $metadata['terminationReason'] = $reason->value;
        if ($reason === RunTerminationReason::Cancelled) {
            return ToolResult::aborted($text, $metadata);
        }
        if (! AgentRunOutcome::succeeded($reason)) {
            return ToolResult::error(
                "Sub-agent stopped ({$reason->value}): ".$text,
                $metadata,
                safeError: $reason->value,
            );
        }

        return ToolResult::success($text, $metadata);
    }

    /** @return array<string, int|bool|string> */
    public static function usageFor(AgentLoop $loop): array
    {
        $usage = [
            'input_tokens' => $loop->getTotalInputTokens(),
            'output_tokens' => $loop->getTotalOutputTokens(),
            'cache_creation_tokens' => $loop->getCacheCreationTokens(),
            'cache_read_tokens' => $loop->getCacheReadTokens(),
            'last_turn_input_tokens' => $loop->getLastTurnInputTokens(),
            'cost_available' => $loop->isCostEstimateAvailable(),
        ];
        $context = $loop->getRunContext();
        if ($context !== null && ($context->planExitMode !== 'return' || $context->settings->getPermissionMode()->value === 'plan')) {
            $usage['permission_mode'] = $context->settings->getPermissionMode()->value;
        }
        if (($goal = $loop->goalState()) !== null) {
            $usage['goal_status'] = $goal['status'];
            $usage['goal_checks'] = $goal['checks'];
        }
        if ($loop->getCostTracker()->shouldWarn()) {
            $usage['budget_warning'] = true;
        }

        return $usage;
    }

    public static function capture(AgentRunOutcome $outcome, AgentLoop $loop): self
    {
        return new self(
            $outcome->text,
            self::usageFor($loop),
            [
                'inputTokens' => $loop->getLocalInputTokens(),
                'outputTokens' => $loop->getLocalOutputTokens(),
            ],
            $loop->getEstimatedCost(),
            $loop->getLocalEstimatedCost(),
            $loop->getSessionManager()->getSessionId(),
            $loop->getLastRunTurns(),
            $outcome->status,
            $outcome->terminationReason,
        );
    }
}
