<?php

namespace HaoCode\Services\Agent\Runtime;

use HaoCode\Services\Agent\AgentRunContext;
use HaoCode\Services\Agent\ContextBudget;
use HaoCode\Services\Agent\MessageHistory;

use HaoCode\Sdk\HumanInterrupt;
use HaoCode\Sdk\HumanInterruptException;
use HaoCode\Sdk\HumanActionRequest;
use HaoCode\Services\Compact\ContextCompactor;
use HaoCode\Services\Cost\CostTracker;
use HaoCode\Services\Hitl\HitlAllowlist;
use HaoCode\Services\Hitl\HitlReviewer;
use HaoCode\Services\Hitl\SmartInterruptDecider;
use HaoCode\Services\Hooks\HookExecutor;
use HaoCode\Services\Permissions\PermissionChecker;
use HaoCode\Services\Session\SessionManager;
use HaoCode\Services\Telemetry\PhoenixTracer;
use HaoCode\Services\ToolResult\ToolResultStorage;
use HaoCode\Tools\ToolRegistry;
use HaoCode\Tools\ToolUseContext;

trait AgentRunSnapshots
{

    /**
     * Capture the scoped child-run identity needed for a process-safe resume.
     *
     * @return array<string, mixed>
     */
    private function buildRunSnapshot(int $turnCount): array
    {
        return $this->snapshotCoordinator->build(
            $turnCount,
            $this->maxTurns,
            $this->getCurrentWorkingDirectory(),
            $this->runContext,
            $this->effectiveAllowedTools(),
            $this->toolOrchestrator,
            $this->runBaseModel,
            $this->getEstimatedCost(),
            $this->getTotalInputTokens(),
            $this->getTotalOutputTokens(),
            $this->getCacheCreationTokens(),
            $this->getCacheReadTokens(),
            $this->lastTurnInputTokens,
            $this->sandboxRuntime,
            $this->runJournal,
        ) + [
            'revealed_tools' => $this->revealedTools()->snapshot(),
            'goal_state' => $this->goalState(),
        ];
    }

    /** @param array<string, mixed> $checkpoint */
    private function queueCheckpointReadReceiptsForVisibleResults(array $checkpoint, ToolUseContext $context): void
    {
        $snapshot = $checkpoint['pending_read_file_state'] ?? null;
        if (is_array($snapshot) && $snapshot !== []) {
            $context->queueReadReceiptSnapshotForCurrentBatch($snapshot);
        }
    }

    /** @return string[] */
    private function effectiveAllowedTools(): array
    {
        return $this->toolProjection()->effectiveAllowedTools();
    }

    /** @return array<int, array<string, mixed>> */
    private function getActiveSkillApiTools(): array
    {
        return $this->toolProjection()->activeApiTools();
    }

    /** @return array<int, array<string, mixed>> */
    private function structuredOnlyApiTools(): array
    {
        return $this->toolProjection()->structuredOnlyApiTools();
    }

    private function toolProjection(): AgentLoopToolProjection
    {
        return new AgentLoopToolProjection(
            $this->toolRegistry,
            $this->toolOrchestrator,
            $this->runContext,
            $this->revealedTools(),
            $this->maxEstimatedInputTokens,
        );
    }

    private function withInitialTurnContext(string|array $userInput): string|array
    {
        $turnContext = $this->contextBuilder->buildTurnContext();
        if ($turnContext === '') {
            return $userInput;
        }

        $contextBlock = [
            'type' => 'text',
            'text' => "# Initial workspace context\n\n{$turnContext}",
        ];

        if (is_array($userInput)) {
            return array_merge([$contextBlock], $userInput);
        }

        return [
            $contextBlock,
            ['type' => 'text', 'text' => $userInput],
        ];
    }

    private function throwContextBudgetExceeded(int $estimatedTokens): never
    {
        throw new \RuntimeException(
            'Estimated model input exceeds the safe context budget after emergency compaction '.
            sprintf('(estimated %d tokens; safe limit %d). ', $estimatedTokens, $this->maxEstimatedInputTokens).
            'The estimate includes system instructions, conversation history, and advertised tools. '.
            'Reduce the user input, project instructions, or advertised tools.',
        );
    }

    private function synchronizeRuntimeContextBudget(): void
    {
        $settings = $this->runContext?->settings;
        if ($settings === null) {
            return;
        }

        $this->maxEstimatedInputTokens = ContextBudget::safeInputLimit(
            $settings->getContextWindow(),
            $settings->getMaxTokens(),
        );
        $this->contextCompactor->updateLimits(
            $settings->getContextWindow(),
            $this->maxEstimatedInputTokens,
        );
    }

    /** @internal */
    public function getMaxEstimatedInputTokens(): int
    {
        return $this->maxEstimatedInputTokens;
    }

    public function getTotalInputTokens(): int
    {
        return $this->runContext?->usageAccumulator?->getInputTokens() ?? $this->costTracker->localUsage()->getInputTokens();
    }

    /** @internal */
    public function getLocalInputTokens(): int
    {
        return $this->costTracker->localUsage()->getInputTokens();
    }

    public function getLastTurnInputTokens(): int
    {
        return $this->lastTurnInputTokens;
    }

    public function getLastRunTurns(): int
    {
        return $this->lastRunTurns;
    }

    public function getTotalOutputTokens(): int
    {
        return $this->runContext?->usageAccumulator?->getOutputTokens() ?? $this->costTracker->localUsage()->getOutputTokens();
    }

    /** @internal */
    public function getLocalOutputTokens(): int
    {
        return $this->costTracker->localUsage()->getOutputTokens();
    }

    public function getEstimatedCost(): float
    {
        return $this->costTracker->getTotalCost();
    }

    /** @internal */
    public function getLocalEstimatedCost(): float
    {
        return $this->costTracker->getLocalTotalCost();
    }

    public function isCostEstimateAvailable(): bool
    {
        return $this->costTracker->isPricingAvailable();
    }

    public function getCostTracker(): CostTracker
    {
        return $this->costTracker;
    }

    /** @internal */
    public function getBudgetLedger(): ?\HaoCode\Services\Cost\BudgetLedger
    {
        return $this->runContext?->budgetLedger;
    }

    /** @internal */
    public function getRunContext(): ?AgentRunContext
    {
        return $this->runContext;
    }

    /** @return list<string> @internal */
    public function getRegisteredToolNames(): array
    {
        $names = array_keys($this->toolRegistry->getAllTools());
        sort($names);

        return $names;
    }

    /** @return array<string, array<string, mixed>> @internal */
    public function getToolManifest(): array
    {
        return $this->toolRegistry->manifest();
    }

    public function getCacheCreationTokens(): int
    {
        return $this->runContext?->usageAccumulator?->getCacheCreationTokens()
            ?? $this->costTracker->localUsage()->getCacheCreationTokens();
    }

    public function getCacheReadTokens(): int
    {
        return $this->runContext?->usageAccumulator?->getCacheReadTokens()
            ?? $this->costTracker->localUsage()->getCacheReadTokens();
    }

    public function getMessageHistory(): MessageHistory
    {
        return $this->messageHistory;
    }

    public function getSessionManager(): SessionManager
    {
        return $this->sessionManager;
    }

    /**
     * Install a run-lifetime skill capability envelope (used by forked skills).
     *
     * @param  list<string>|null  $allowedTools
     * @internal
     */
    public function setBaseSkillScope(?array $allowedTools): void
    {
        $this->toolOrchestrator->setBaseSkillScope($allowedTools);
    }

    /** @internal */
    public function restoreRunSnapshot(array $snapshot): void
    {
        $metrics = $this->snapshotCoordinator->restore(
            $snapshot,
            $this->runJournal,
            $this->toolOrchestrator,
            $this->costTracker,
            $this->runContext,
        );
        $this->revealedTools()->revealMany(array_intersect(
            $snapshot['revealed_tools'] ?? [],
            array_keys($this->toolRegistry->getAllTools()),
        ));
        $local = $this->costTracker->localUsage();
        $local->reset();
        $local->add($metrics['input'], $metrics['output'], $metrics['cache_creation'], $metrics['cache_read']);
        $this->lastTurnInputTokens = $metrics['last_input'];
    }

    /**
     * Queue committed read receipts restored from a prior session transcript so
     * follow-up turns do not have to re-read unchanged files.
     *
     * @param array<string, array<string, mixed>> $snapshot
     * @internal
     */
    public function restoreReadFileState(array $snapshot): void
    {
        if ($snapshot === []) {
            return;
        }
        $this->lastPersistedReadFileState = $snapshot;
        if ($this->toolUseContext !== null) {
            $this->toolUseContext->mergeReadFileStateSnapshot($snapshot);

            return;
        }
        $this->restoredReadFileState = $snapshot;
    }

    public function resetSessionMetrics(): void
    {
        $this->aborted = false;
        $this->sessionStarted = false;
        $this->restoredReadFileState = [];
        $this->lastPersistedReadFileState = [];
        $this->runContext?->usageAccumulator?->reset();
        $this->lastTurnInputTokens = 0;
        $this->lastRunTurns = 0;
        $this->costTracker->reset();
    }
}
