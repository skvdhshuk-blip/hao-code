<?php

namespace HaoCode\Services\Agent;

use HaoCode\Services\Agent\Runtime\AgentLoopToolProjection;
use HaoCode\Services\Agent\Runtime\AgentRunSnapshots;
use HaoCode\Services\Agent\Runtime\AgentTurnLoop;
use HaoCode\Services\Agent\Runtime\RevealedTools;

use HaoCode\Sdk\HumanInterrupt;
use HaoCode\Sdk\RunSteer;
use HaoCode\Services\Compact\ContextCompactor;
use HaoCode\Services\Cost\CostTracker;
use HaoCode\Services\Hooks\HookExecutor;
use HaoCode\Services\Permissions\PermissionChecker;
use HaoCode\Services\Run\RunJournal;
use HaoCode\Services\Session\SessionManager;
use HaoCode\Services\Telemetry\PhoenixTracer;
use HaoCode\Services\Telemetry\RunTraceContext;
use HaoCode\Services\ToolResult\ToolResultStorage;
use HaoCode\Tools\ToolRegistry;
use HaoCode\Sdk\HumanInterruptException;
use HaoCode\Tools\ToolUseContext;

class AgentLoop
{
    use AgentTurnLoop;
    use AgentRunSnapshots;
    private int $maxTurns = 50;
    private int $maxMalformedToolInputRetries = 4;
    private int $maxTotalMalformedToolInputRetries = 10;
    private int $maxIncompleteResponseRetries = 2;
    private bool $aborted = false;
    private bool $sessionStarted = false;

    /** @var array<int, array<string, mixed>>|null Cache-stable prompt for this loop/session. */
    private ?array $systemPrompt = null;

    /** Tracks the most recent API call's input token count for auto-compact decisions. */
    private int $lastTurnInputTokens = 0;

    /** Number of logical agent turns consumed by the most recent run. */
    private int $lastRunTurns = 0;

    private bool $autoTitleGenerated = false;

    private ?string $workingDirectory = null;

    private CancellationToken $cancellationToken;

    private ?ToolUseContext $toolUseContext = null;

    /** @var array<string, array<string, mixed>> Read receipts loaded from a resumed session. */
    private array $restoredReadFileState = [];

    /** @var array<string, array<string, mixed>> Last committed read receipts persisted to transcript. */
    private array $lastPersistedReadFileState = [];

    private ?string $interruptSourceAgentId = null;

    private ?string $interruptSourceTeam = null;

    private ?\Closure $eventPump = null;

    /** @var \Closure(\HaoCode\Sdk\Message): void|null */
    private ?\Closure $autoDecisionHandler = null;

    /** @var \Closure(): bool|null */
    private ?\Closure $abortRequestedChecker = null;

    /** Settles smart/auto HITL batches; its decider is reset per run. */
    private readonly SmartInterruptSettlement $interruptSettlement;

    /** Most recent user input, used as guardian-review context in smart HITL mode. */
    private ?string $lastUserPrompt = null;

    /** Live sandbox for this run; used to export a durable HITL lease. */
    private ?\HaoCode\Sdk\Sandbox\SandboxRuntime $sandboxRuntime = null;

    /** When true, model turns advertise no tools (structured JSON correction). */
    private bool $forceNoTools = false;

    /** Deferred tool names discovered by ToolSearch in this run. */
    private ?RevealedTools $revealedTools = null;

    private int $runCallOffset = 0;
    /** @var list<array<string, mixed>> */
    private array $lastRunModelCalls = [];

    private ?AgentResponseRetryPolicy $responseRetryPolicy = null;

    private readonly RunStateLifecycle $runStateLifecycle;

    private readonly AgentSnapshotCoordinator $snapshotCoordinator;

    private readonly AgentTranscriptLifecycle $transcriptLifecycle;

    private readonly RepeatedToolFailureDetector $repeatedToolFailureDetector;

    private readonly AgentFinalResponseCoordinator $finalResponseCoordinator;

    /** Model-facing text owed at the next turn boundary (background notices, reminders, plan hand-off). */
    private readonly TurnInjectionQueue $turnInjections;

    private RunSteer $runSteer;

    /** Optional end-of-run goal check; null when the run has no configured goal. */
    private ?GoalVerificationPolicy $goalVerifier = null;

    /** Parent model captured for the current user turn, including HITL snapshots. */
    private ?string $runBaseModel = null;

    private function completeRunOutcome(AgentRunOutcome $outcome): AgentRunOutcome
    {
        $outcome = $this->goalVerifier?->finish($this->sessionManager, $outcome) ?? $outcome;
        $this->runStateLifecycle->complete($outcome, $this->lastRunTurns, [
            'input_tokens' => $this->costTracker->localUsage()->getInputTokens(),
            'output_tokens' => $this->costTracker->localUsage()->getOutputTokens(),
            'cache_creation_tokens' => $this->costTracker->localUsage()->getCacheCreationTokens(),
            'cache_read_tokens' => $this->costTracker->localUsage()->getCacheReadTokens(),
        ]);

        return $outcome;
    }

    private function failRunOutcome(\Throwable $error): void
    {
        $this->goalVerifier?->record($this->sessionManager, $error instanceof HumanInterruptException ? 'pending_approval' : 'failed');
        $snapshot = $error instanceof HumanInterruptException
            ? $this->buildRunSnapshot($this->lastRunTurns)
            : [];
        $this->runStateLifecycle->fail($error, $this->lastRunTurns, $snapshot);
    }

    /** @internal */
    public function markSessionResumed(): void
    {
        $this->sessionStarted = true;
        $this->transcriptLifecycle->bindToolResultStorage();
    }


    public function __construct(
        private readonly QueryEngine $queryEngine,
        private readonly ToolOrchestrator $toolOrchestrator,
        private readonly ContextBuilder $contextBuilder,
        private readonly MessageHistory $messageHistory,
        private readonly PermissionChecker $permissionChecker,
        private readonly SessionManager $sessionManager,
        private readonly ContextCompactor $contextCompactor,
        private readonly CostTracker $costTracker,
        private readonly ToolRegistry $toolRegistry,
        private readonly ?HookExecutor $hookExecutor = null,
        private readonly ?PhoenixTracer $tracer = null,
        ?CancellationToken $cancellationToken = null,
        private int $maxEstimatedInputTokens = ContextBudget::MAX_ESTIMATED_INPUT_TOKENS,
        private readonly ?AgentRunContext $runContext = null,
        private readonly ?\HaoCode\Services\Api\LlmProvider $provider = null,
        private readonly ?RunJournal $runJournal = null,
    ) {
        $this->cancellationToken = $cancellationToken ?? new CancellationToken();
        $this->responseRetryPolicy = new AgentResponseRetryPolicy($toolRegistry);
        $this->runStateLifecycle = new RunStateLifecycle($runJournal);
        $this->snapshotCoordinator = new AgentSnapshotCoordinator;
        $this->transcriptLifecycle = new AgentTranscriptLifecycle($sessionManager, $toolOrchestrator);
        $this->repeatedToolFailureDetector = new RepeatedToolFailureDetector;
        $this->finalResponseCoordinator = new AgentFinalResponseCoordinator;
        $this->turnInjections = new TurnInjectionQueue;
        $this->runSteer = new RunSteer;
        $this->interruptSettlement = new SmartInterruptSettlement(
            $sessionManager,
            $toolOrchestrator,
            $this->runStateLifecycle,
            $runContext,
        );
    }

    /**
     * Queue for model-facing text delivered at the next turn boundary.
     *
     * @internal
     */
    public function turnInjections(): TurnInjectionQueue
    {
        return $this->turnInjections;
    }

    /**
     * Inbox for messages sent while this run is in progress.
     *
     * @internal
     */
    public function runSteer(): RunSteer
    {
        return $this->runSteer;
    }

    /**
     * Replace the inbox so a host can share one object with the loop.
     *
     * @internal
     */
    public function attachRunSteer(RunSteer $steer): void
    {
        $this->runSteer = $steer;
    }

    /**
     * Configure goal-directed behaviour for this run.
     *
     * Both parts are opt-in. Without a reminder config nothing is injected; without
     * a goal the run finishes as soon as the model stops calling tools.
     *
     * @param  array{recapEvery?: int, fullEvery?: int}|null  $reminder
     *
     * @internal
     */
    public function configureGoal(
        ?string $goal,
        ?array $reminder = null,
        int $verificationRounds = 1,
        ?\Closure $verifier = null,
        ?array $snapshot = null,
    ): void {
        $goal = $goal === null ? null : (trim($goal) === '' ? null : trim($goal));

        if ($reminder !== null) {
            $this->turnInjections->addProducer(new GoalReminderPolicy(
                $goal,
                (int) ($reminder['recapEvery'] ?? 5),
                (int) ($reminder['fullEvery'] ?? 10),
                fn (): ?string => $this->lastUserPrompt,
            ));
        }

        $this->goalVerifier = $goal !== null
            ? new GoalVerificationPolicy($goal, $verificationRounds, $verifier, $snapshot)
            : null;
    }

    public function goalState(): ?array
    {
        return $this->goalVerifier?->snapshot();
    }

    private function responseRetryPolicy(): AgentResponseRetryPolicy
    {
        return $this->responseRetryPolicy ??= new AgentResponseRetryPolicy(
            isset($this->toolRegistry) ? $this->toolRegistry : null,
        );
    }

    public function setPermissionPromptHandler(callable $handler): void
    {
        $this->toolOrchestrator->setPermissionPromptHandler($handler);
    }

    public function setMaxTurns(int $maxTurns): void
    {
        if ($maxTurns < 1) {
            throw new \InvalidArgumentException('maxTurns must be >= 1.');
        }

        $this->maxTurns = $maxTurns;
    }

    public function supportsImages(): bool
    {
        return $this->runContext?->settings->supportsImages() ?? true;
    }

    public function supportsTools(): bool
    {
        return $this->runContext?->settings->supportsTools() ?? true;
    }

    public function revealedTools(): RevealedTools
    {
        return $this->revealedTools ??= new RevealedTools;
    }

    public function maxContextImages(): ?int
    {
        return $this->runContext?->settings->getMaxContextImages();
    }

    public function modelName(): ?string
    {
        return $this->runContext?->settings->getModel();
    }

    public function contextWindow(): ?int
    {
        return $this->runContext?->settings->getContextWindow();
    }

    public function maxOutputTokens(): ?int
    {
        return $this->runContext?->settings->getMaxTokens();
    }

    /** @return list<array<string, mixed>> */
    public function modelCalls(): array { return $this->lastRunModelCalls; }

    /** @return array{system: array<int, array<string, mixed>>, tools: array<int, array<string, mixed>>} @internal */
    public function previewPrompt(): array
    {
        return [
            'system' => $this->contextBuilder->buildSystemPrompt(),
            'tools' => ! $this->supportsTools()
                ? []
                : ($this->forceNoTools ? $this->structuredOnlyApiTools() : $this->getActiveSkillApiTools()),
        ];
    }

    /**
     * Bind the run's sandbox so interrupt snapshots can reattach the same root.
     *
     * @internal
     */
    public function attachSandboxRuntime(?\HaoCode\Sdk\Sandbox\SandboxRuntime $sandboxRuntime): void
    {
        $this->sandboxRuntime = $sandboxRuntime;
    }

    /**
     * Force the next {@see run()} to advertise zero tools (structured correction).
     *
     * @internal
     */
    public function forceNoTools(bool $enabled = true): void
    {
        $this->forceNoTools = $enabled;
    }

    /**
     * Register a non-blocking external event pump invoked between agent turns.
     * Replaces any existing pump. Prefer {@see appendEventPump()} when composing.
     *
     * @internal
     */
    public function setEventPump(?callable $eventPump): void
    {
        $this->eventPump = $eventPump === null ? null : \Closure::fromCallable($eventPump);
    }

    /**
     * Chain an additional event pump after any existing one (e.g. MCP poll + abort).
     *
     * @internal
     */
    public function appendEventPump(callable $eventPump): void
    {
        $next = \Closure::fromCallable($eventPump);
        $prev = $this->eventPump;
        $this->eventPump = static function () use ($prev, $next): void {
            if ($prev !== null) {
                ($prev)();
            }
            ($next)();
        };
    }

    /**
     * Register a handler invoked with each Message::autoDecision event emitted
     * by the smart/auto HITL decider. Streaming entry points use this to yield
     * the events; non-streaming callers may leave it unset.
     *
     * @internal
     */
    public function setAutoDecisionHandler(?callable $handler): void
    {
        $this->autoDecisionHandler = $handler === null ? null : \Closure::fromCallable($handler);
    }

    /**
     * Re-synchronize an external cancellation source after per-operation state
     * is reset and before any provider request is started.
     *
     * @internal
     */
    public function setAbortRequestedChecker(?callable $checker): void
    {
        $this->abortRequestedChecker = $checker === null ? null : \Closure::fromCallable($checker);
    }

    public function setWorkingDirectory(string $dir): void
    {
        $this->workingDirectory = $dir;
        $this->toolUseContext = null;
        $this->sessionManager->setCurrentWorkingDirectory($dir);
    }

    /** @internal */
    public function getCurrentWorkingDirectory(): ?string
    {
        return $this->workingDirectory ?? $this->runContext?->workingDirectory;
    }

    /**
     * Keep the loop/session cwd in sync with a worktree transition made by a
     * tool without discarding the live ToolUseContext or its read receipts.
     *
     * @internal
     */
    private function synchronizeToolWorkingDirectory(string $directory): void
    {
        $this->workingDirectory = $directory;
        $this->sessionManager->setCurrentWorkingDirectory($directory);
    }

    public function abort(): void
    {
        $this->aborted = true;
        $this->cancellationToken->cancel();
    }

    public function isAborted(): bool
    {
        return $this->isCancellationRequested();
    }

    private function isCancellationRequested(): bool
    {
        return $this->aborted || $this->cancellationToken->isCancelled();
    }

    /**
     * Run the agent loop for a user message.
     *
     * @param  string|array  $userInput  Plain text, or array of content blocks for mixed text+image
     * @return string The final assistant response text
     */
    public function run(
        string|array $userInput,
        ?callable $onTextDelta = null,
        ?callable $onToolStart = null,
        ?callable $onToolComplete = null,
        ?callable $onTurnStart = null,
        ?callable $onThinkingDelta = null,
    ): string {
        return $this->runOutcome(
            $userInput,
            $onTextDelta,
            $onToolStart,
            $onToolComplete,
            $onTurnStart,
            $onThinkingDelta,
        )->text;
    }

    /** @internal */
    public function runOutcome(
        string|array $userInput,
        ?callable $onTextDelta = null,
        ?callable $onToolStart = null,
        ?callable $onToolComplete = null,
        ?callable $onTurnStart = null,
        ?callable $onThinkingDelta = null,
    ): AgentRunOutcome {
        $this->transcriptLifecycle->assertUsable();
        $this->runCallOffset = $this->runContext?->usageAccumulator?->modelCallCount() ?? 0;
        $inputEvent = $this->runStateLifecycle->begin($userInput);
        $originalModel = $this->runContext?->settings->getModel();
        $this->runBaseModel = $originalModel;
        $this->toolOrchestrator->resetSkillScope();
        $agentSpan = $this->tracer?->startSpan(
            name: 'agent.run',
            openInferenceKind: PhoenixTracer::KIND_AGENT,
            attributes: array_merge([
                'input.value' => is_string($userInput) ? $userInput : json_encode($userInput, JSON_UNESCAPED_UNICODE),
                'input.mime_type' => is_string($userInput) ? 'text/plain' : 'application/json',
                'session.id' => $this->sessionManager->getSessionId(),
            ], RunTraceContext::attributes($this->runJournal, $inputEvent?->eventId)),
        );
        $agentScope = $agentSpan?->activate();

        try {
            if (! $this->forceNoTools) {
                $this->goalVerifier?->start($this->sessionManager);
            }
            $outcome = $this->runInternal($userInput, $onTextDelta, $onToolStart, $onToolComplete, $onTurnStart, $onThinkingDelta);
            $this->lastRunModelCalls = $this->runContext?->usageAccumulator
                ?->modelCallsSince($this->runCallOffset) ?? [];
            // Route through PhoenixTracer::setAttribute so redact_messages
            // masks the agent's final answer; a direct setAttribute bypasses
            // the sanitizer that startSpan() applies to its initial attributes.
            $this->tracer?->setAttribute($agentSpan, 'output.value', $outcome->text);
            $this->tracer?->setAttribute($agentSpan, 'llm.token_count.prompt', $this->costTracker->localUsage()->getInputTokens());
            $this->tracer?->setAttribute($agentSpan, 'llm.token_count.completion', $this->costTracker->localUsage()->getOutputTokens());
            return $this->completeRunOutcome($outcome);
        } catch (\Throwable $e) {
            $this->failRunOutcome($e);
            $this->tracer?->recordException($agentSpan, $e);
            throw $e;
        } finally {
            if ($originalModel !== null && $this->toolOrchestrator->getActiveSkillModelOverride() !== null) {
                $this->runContext?->settings->set('model', $originalModel);
            }
            $this->toolOrchestrator->resetSkillScope();
            $this->cancellationToken->close();
            $this->runBaseModel = null;
            $agentScope?->detach();
            $agentSpan?->end();
        }
    }

    /**
     * Resolve a durable interrupt and continue the model loop without adding a new user message.
     *
     * @param array<int, HumanDecision|array<string, mixed>> $decisions
     * @internal
     */
    public function resumeInterrupt(
        string $interruptId,
        array $decisions,
        ?callable $onTextDelta = null,
        ?callable $onToolStart = null,
        ?callable $onToolComplete = null,
        ?callable $onTurnStart = null,
        ?callable $onThinkingDelta = null,
    ): string {
        return $this->resumeInterruptOutcome(
            $interruptId,
            $decisions,
            $onTextDelta,
            $onToolStart,
            $onToolComplete,
            $onTurnStart,
            $onThinkingDelta,
        )->text;
    }

    /** @internal */
    public function resumeInterruptOutcome(
        string $interruptId,
        array $decisions,
        ?callable $onTextDelta = null,
        ?callable $onToolStart = null,
        ?callable $onToolComplete = null,
        ?callable $onTurnStart = null,
        ?callable $onThinkingDelta = null,
    ): AgentRunOutcome {
        $this->transcriptLifecycle->assertUsable();
        $this->runCallOffset = $this->runContext?->usageAccumulator?->modelCallCount() ?? 0;
        $originalModel = $this->runContext?->settings->getModel();
        $this->runBaseModel = $originalModel;
        try {
            if ($this->abortRequestedChecker !== null && ($this->abortRequestedChecker)()) {
                $this->lastRunTurns = 0;
                $this->abort();

                $outcome = AgentRunOutcome::cancelled();
                return $this->completeRunOutcome($outcome);
            }
            $context = $this->toolUseContext ??= new ToolUseContext(
                workingDirectory: $this->workingDirectory ?? (getcwd() ?: '/'),
                sessionId: $this->sessionManager->getSessionId(),
                shouldAbort: fn (): bool => $this->cancellationToken->isCancelled(),
                runContext: $this->runContext,
                provider: $this->provider,
                toolRegistry: $this->toolRegistry,
                onWorkingDirectoryChanged: function (string $directory): void {
                    $this->synchronizeToolWorkingDirectory($directory);
                },
                turnInjections: $this->turnInjections,
                planFilePath: $this->sessionManager->getPlanFilePath(),
                revealedTools: $this->revealedTools(),
            );
            if ($this->restoredReadFileState !== []) {
                $context->mergeReadFileStateSnapshot($this->restoredReadFileState);
                $this->restoredReadFileState = [];
            }
            $context->beginReadReceiptBatch();
            $readReceiptBatchCommitted = false;
            try {
                $resolution = (new HumanInterruptCoordinator($this->sessionManager, $this->toolOrchestrator))->resolve(
                    $interruptId,
                    $decisions,
                    $context,
                    $onToolStart,
                    $onToolComplete,
                    function () use ($interruptId, $decisions): void {
                        $this->runStateLifecycle->resume($interruptId, $decisions);
                    },
                );
                $this->interruptSourceAgentId = $resolution['interrupt']->sourceAgentId;
                $this->interruptSourceTeam = $resolution['interrupt']->sourceTeam;
                $this->queueCheckpointReadReceiptsForVisibleResults($resolution['checkpoint'], $context);
                $modelOverride = $this->toolOrchestrator->getActiveSkillModelOverride();
                if ($modelOverride !== null) {
                    $this->runContext?->settings->set('model', $modelOverride);
                }
                [$injected] = $this->turnInjections->drainForTools(0, $this->sessionManager->getSessionId());
                $this->messageHistory->addToolResultMessage($resolution['results'], $injected);
                $this->goalVerifier?->noteToolResults($resolution['results']);
                $context->commitReadReceiptBatch();
                $readReceiptBatchCommitted = true;
            } finally {
                if (! $readReceiptBatchCommitted) {
                    $context->discardReadReceiptBatch();
                }
            }

            $outcome = $this->runInternal(null, $onTextDelta, $onToolStart, $onToolComplete, $onTurnStart, $onThinkingDelta);
            return $this->completeRunOutcome($outcome);
        } catch (\Throwable $error) {
            $this->failRunOutcome($error);
            throw $error;
        } finally {
            if ($originalModel !== null && $this->toolOrchestrator->getActiveSkillModelOverride() !== null) {
                $this->runContext?->settings->set('model', $originalModel);
            }
            $this->toolOrchestrator->resetSkillScope();
            $this->cancellationToken->close();
            $this->runBaseModel = null;
            $this->lastRunModelCalls = $this->runContext?->usageAccumulator
                ?->modelCallsSince($this->runCallOffset) ?? [];
        }
    }

}
