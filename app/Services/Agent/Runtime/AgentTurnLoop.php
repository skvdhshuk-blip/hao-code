<?php

namespace HaoCode\Services\Agent\Runtime;

use HaoAgent\Core\Loop\LoopControl;
use HaoAgent\Core\Loop\TurnLoop;
use HaoCode\Contracts\RunTerminationReason;
use HaoCode\Services\Agent\AgentRunOutcome;
use HaoCode\Services\Agent\ContextBudget;
use HaoCode\Services\Agent\ReadReceiptVisibility;
use HaoCode\Services\Agent\StreamingToolExecutor;
use HaoCode\Services\Agent\StreamProcessor;
use HaoCode\Services\Agent\ToolCall;
use HaoCode\Services\Agent\TurnInjectionQueue;

use HaoCode\Sdk\HumanInterrupt;
use HaoCode\Sdk\HumanInterruptException;
use HaoCode\Sdk\HumanActionRequest;
use HaoCode\Tools\Structured\SubmitStructuredResultTool;
use HaoCode\Tools\ToolUseContext;

trait AgentTurnLoop
{
    private function runInternal(
        string|array|null $userInput,
        ?callable $onTextDelta,
        ?callable $onToolStart,
        ?callable $onToolComplete,
        ?callable $onTurnStart,
        ?callable $onThinkingDelta = null,
    ): AgentRunOutcome {
        $this->aborted = false;
        $this->cancellationToken->reset();
        $this->interruptSettlement->reset();
        $this->lastRunTurns = 0;
        if ($this->abortRequestedChecker !== null && ($this->abortRequestedChecker)()) {
            $this->abort();
            return AgentRunOutcome::cancelled();
        }
        if ($this->isCancellationRequested()) {
            return AgentRunOutcome::cancelled();
        }
        if ($this->costTracker->shouldStop()) {
            return AgentRunOutcome::budgetExhausted($this->costTracker->getSummary());
        }
        if (is_string($userInput)) {
            $this->lastUserPrompt = $userInput;
        } elseif (is_array($userInput)) {
            $encoded = json_encode($userInput, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            $this->lastUserPrompt = is_string($encoded) ? $encoded : null;
        }
        $isSessionStart = ! $this->sessionStarted;
        if ($userInput !== null) {
            $modelInput = $isSessionStart
                ? $this->withInitialTurnContext($userInput)
                : $userInput;
            // Anything owed since the previous run (a background task that finished
            // between two send() calls) rides along on this user message.
            $carriedOver = $this->turnInjections->drain(0, $this->sessionManager->getSessionId());
            if ($carriedOver !== null) {
                $modelInput = TurnInjectionQueue::appendTextBlock($modelInput, $carriedOver);
            }
            $this->transcriptLifecycle->recordUserInput(
                $userInput,
                $modelInput,
                $isSessionStart,
                $this->messageHistory,
            );
        }
        // Fire SessionStart hook on the very first user turn
        if ($isSessionStart) {
            $this->sessionStarted = true;
            $this->transcriptLifecycle->bindToolResultStorage();
            $this->hookExecutor?->execute('SessionStart', [
                'session_id' => $this->sessionManager->getSessionId(),
            ]);
        }

        $loop = new TurnLoop(
            $this->runSteer,
            fn (string $text) => $this->transcriptLifecycle->recordSyntheticUserMessage($text, $this->messageHistory),
            $this->isCancellationRequested(...),
        );
        $answerOnly = $this->forceNoTools;
        if ($userInput === null && ($termination = $this->turnInjections->takeTermination()) !== null) {
            if (! $this->reviewSubmission($loop, $termination, 0)) {
                return AgentRunOutcome::terminated($termination['reason'], $termination['text']);
            }
            $answerOnly = true;
        }
        $state = new AgentTurnState(
            $loop,
            $userInput,
            $this->systemPrompt ??= $this->contextBuilder->buildSystemPrompt(),
            $answerOnly,
        );

        $outcome = $loop->run(
            maxTurns: $this->maxTurns,
            request: fn (int $turn, bool $firstAttempt, callable $shouldAbort) => $this->requestModelTurn(
                $state, $turn, $firstAttempt, $shouldAbort,
                $onTextDelta, $onToolStart, $onToolComplete, $onTurnStart, $onThinkingDelta,
            ),
            answer: fn (StreamProcessor $reply, int $turn) => $this->acceptAnswer($state, $reply, $turn),
            tools: fn (StreamProcessor $reply, array $calls, int $turn) => $this->executeToolTurn(
                $state, $reply, $calls, $turn, $onToolStart, $onToolComplete,
            ),
            beforeTurn: fn () => $this->eventPump === null ? null : ($this->eventPump)(),
            release: fn () => $state->release($this->toolUseContext, $this->isCancellationRequested()),
        );
        if ($outcome instanceof AgentRunOutcome) {
            return $outcome;
        }
        if ($outcome === LoopControl::Cancelled || $this->isCancellationRequested()) {
            return AgentRunOutcome::cancelled();
        }

        $this->synchronizeRuntimeContextBudget();

        return $this->finalResponseCoordinator->finalize(
            $state->systemPrompt,
            $onTextDelta,
            $onThinkingDelta,
            $state->finalizationReason,
            $this->maxTurns,
            $this->maxEstimatedInputTokens,
            $this->lastRunTurns,
            $this->contextCompactor,
            $this->messageHistory,
            $this->queryEngine,
            $this->contextBuilder,
            $this->costTracker,
            $this->transcriptLifecycle,
            $this->hookExecutor,
            $this->sessionManager,
            fn (): bool => $this->cancellationToken->isCancelled(),
            function (int $input, array $messages): void {
                if ($input > 0) {
                    $this->lastTurnInputTokens = $input;
                }
                $this->turnInjections->acknowledge($messages);
            },
            $this->maxContextImages(),
            fn (string $text): bool => $this->continueAfterAnswer($loop, $text, $this->maxTurns, false),
        );
    }

    private function requestModelTurn(
        AgentTurnState $state,
        int $turnCount,
        bool $firstAttempt,
        callable $shouldAbort,
        ?callable $onTextDelta,
        ?callable $onToolStart,
        ?callable $onToolComplete,
        ?callable $onTurnStart,
        ?callable $onThinkingDelta,
    ): StreamProcessor|AgentRunOutcome {
        if ($this->costTracker->shouldStop()) {
            return AgentRunOutcome::budgetExhausted($this->costTracker->getSummary());
        }
        $this->synchronizeRuntimeContextBudget();
        if ($firstAttempt) {
            $this->lastRunTurns = $turnCount;
            if ($onTurnStart) {
                $onTurnStart($turnCount);
            }
        }
        // Compaction uses the last request size, never cumulative usage.
        if ($this->contextCompactor->shouldAutoCompact($this->lastTurnInputTokens)) {
            $this->contextCompactor->compact($this->messageHistory);
            if ($this->costTracker->shouldStop()) {
                return AgentRunOutcome::budgetExhausted($this->costTracker->getSummary());
            }
        } elseif ($this->contextCompactor->shouldMicroCompact($this->lastTurnInputTokens)) {
            $this->contextCompactor->microCompact($this->messageHistory);
        }
        // Build the request from the turn-stable system prompt and current history.
        $messages = $this->messageHistory->getMessagesForApi($this->maxContextImages());
        $activeTools = $this->supportsTools()
            ? ($state->answerOnly ? $this->structuredOnlyApiTools() : $this->getActiveSkillApiTools())
            : [];
        $estimatedTokens = ContextBudget::estimateTokens(
            $state->systemPrompt,
            $messages,
            $activeTools,
        );
        if ($estimatedTokens > $this->maxEstimatedInputTokens) {
            $this->contextCompactor->compact($this->messageHistory);
            if ($this->costTracker->shouldStop()) {
                return AgentRunOutcome::budgetExhausted($this->costTracker->getSummary());
            }
            $messages = $this->messageHistory->getMessagesForApi($this->maxContextImages());
            $estimatedTokens = ContextBudget::estimateTokens(
                $state->systemPrompt,
                $messages,
                $activeTools,
            );
            if ($estimatedTokens > $this->maxEstimatedInputTokens) {
                $this->contextCompactor->emergencyCompact($this->messageHistory);
                $messages = $this->messageHistory->getMessagesForApi($this->maxContextImages());
                $estimatedTokens = ContextBudget::estimateTokens(
                    $state->systemPrompt,
                    $messages,
                    $activeTools,
                );
                if ($estimatedTokens > $this->maxEstimatedInputTokens) {
                    $this->throwContextBudgetExceeded($estimatedTokens);
                }
            }
        }
        $state->permissionMode = $this->runContext?->settings->getPermissionMode();
        // Set up streaming tool executor for early tool execution
        $streamingExecutor = $state->executor = new StreamingToolExecutor(
            toolOrchestrator: $this->toolOrchestrator,
            toolRegistry: $this->toolRegistry,
            cancellationToken: $this->cancellationToken,
            disableEarlyExecution: $state->answerOnly || $this->runContext?->responseSchema !== null
                || $this->toolOrchestrator->hasHumanInterruptsConfigured()
                || $this->toolOrchestrator->requiresSequentialToolExecution(),
        );
        $context = $this->toolUseContext ??= new ToolUseContext(
            workingDirectory: $this->workingDirectory ?? getcwd(),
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
        $streamingExecutor->setContext($context, $onToolStart, $onToolComplete);
        $context->beginReadReceiptBatch();
        $state->readReceiptBatchCommitted = false;

        $processor = $this->queryEngine->query(
            systemPrompt: $state->systemPrompt,
            messages: $messages,
            onTextDelta: $onTextDelta,
            onToolBlockComplete: fn (array $block, int $index) => $this->isCancellationRequested() ? null : $streamingExecutor->onToolBlockReady($block, $index),
            onThinkingDelta: $onThinkingDelta,
            shouldAbort: $shouldAbort,
            toolsOverride: $activeTools,
            telemetrySystemPrompt: $this->contextBuilder->getTelemetrySystemPrompt(),
            telemetryMessages: $this->messageHistory->getTelemetryMessagesForApi(),
        );

        $recordedInputTokens = $this->costTracker->recordResponse(
            $processor->usage(),
            $processor->getModel(),
        );
        $rawUsage = $processor->getUsage();
        $hasInvalidInput = (isset($rawUsage['input_tokens']) && (! is_int($rawUsage['input_tokens']) || $rawUsage['input_tokens'] < 0))
            || (isset($rawUsage['context_input_tokens']) && (! is_int($rawUsage['context_input_tokens']) || $rawUsage['context_input_tokens'] < 0));
        if ($recordedInputTokens > 0 || $hasInvalidInput) {
            $this->lastTurnInputTokens = $recordedInputTokens;
        }
        if ($this->isCancellationRequested()) {
            return AgentRunOutcome::cancelled();
        }

        if (! $this->runSteer->isPreemptRequested()) {
            $this->turnInjections->acknowledge($messages);
        }
        if ($this->costTracker->shouldStop()) {
            return AgentRunOutcome::budgetExhausted($this->costTracker->getSummary());
        }

        return $processor;
    }

    private function acceptAnswer(
        AgentTurnState $state,
        StreamProcessor $processor,
        int $turnCount,
    ): AgentRunOutcome|LoopControl {
        $retryPolicy = $this->responseRetryPolicy();
        $assistantMessage = $processor->toAssistantMessage();
        $stopReason = $processor->getStopReason();
        $skipIncompleteAssistantHistory = $retryPolicy
            ->shouldSkipIncompleteAssistantHistory($assistantMessage);
        if ($retryPolicy->shouldRetryIncompleteAssistantResponse(
            $processor,
            $assistantMessage,
            $stopReason,
            $state->incompleteResponseRetries,
            $this->maxIncompleteResponseRetries,
        )) {
            $state->incompleteResponseRetries++;
            if (! $skipIncompleteAssistantHistory
                && $retryPolicy->assistantMessageHasVisibleContent($assistantMessage)) {
                $this->messageHistory->addAssistantMessage($assistantMessage);
                $this->transcriptLifecycle->persistTurn($assistantMessage, []);
            }
            $this->messageHistory->addUserMessage(
                $retryPolicy->buildIncompleteResponseRetryInstruction(
                    $stopReason,
                    $state->incompleteResponseRetries,
                    $skipIncompleteAssistantHistory,
                ),
            );

            return LoopControl::Retry;
        }

        if (! $retryPolicy->assistantMessageHasTextContent($assistantMessage)) {
            throw new \RuntimeException(
                "Model returned an empty final response after {$state->incompleteResponseRetries} retries.",
            );
        }

        $state->incompleteResponseRetries = 0;
        $this->messageHistory->addAssistantMessage($assistantMessage);
        $this->transcriptLifecycle->persistTurn($assistantMessage, []);

        if ($this->continueAfterAnswer($state->loop, $processor->getAccumulatedText(), $turnCount)) {
            $state->answerOnly = $state->answerOnly || $this->runContext?->responseSchema !== null;

            return LoopControl::Retry;
        }

        $this->hookExecutor?->execute('Stop', [
            'session_id' => $this->sessionManager->getSessionId(),
            'turn' => $turnCount,
        ]);

        return AgentRunOutcome::normal($processor->getAccumulatedText());
    }

    /** @param array<int, ToolCall> $toolCalls */
    private function executeToolTurn(
        AgentTurnState $state,
        StreamProcessor $processor,
        array $toolCalls,
        int $turnCount,
        ?callable $onToolStart,
        ?callable $onToolComplete,
    ): AgentRunOutcome|LoopControl {
        $retryPolicy = $this->responseRetryPolicy();
        $assistantMessage = $processor->toAssistantMessage();
        $context = $this->toolUseContext;
        $streamingExecutor = $state->executor;
        $malformedToolUseFailures = $retryPolicy
            ->findMalformedToolUseFailures($toolCalls, $context, $state->answerOnly);
        if ($malformedToolUseFailures !== []) {
            $streamingExecutor->cleanup();
            // Even an invalid submission ends the business-action phase.
            if ($this->runContext?->responseSchema !== null
                && in_array(SubmitStructuredResultTool::NAME, array_column($toolCalls, 'name'), true)) {
                $state->answerOnly = true;
            }

            $failureSignature = $retryPolicy
                ->malformedFailureSignature($malformedToolUseFailures);
            $signatureRetries = $state->malformedToolInputRetries[$failureSignature] ?? 0;

            if ($signatureRetries < $this->maxMalformedToolInputRetries
                && $state->totalMalformedToolInputRetries < $this->maxTotalMalformedToolInputRetries) {
                $signatureRetries++;
                $state->totalMalformedToolInputRetries++;
                $state->malformedToolInputRetries[$failureSignature] = $signatureRetries;
                $assistantMessage = $retryPolicy->sanitizeMalformedToolAssistantMessage(
                    $assistantMessage,
                    $malformedToolUseFailures,
                );
                $toolResults = $retryPolicy
                    ->buildMalformedToolRetryResults($malformedToolUseFailures, $state->answerOnly);
                $this->messageHistory->addAssistantMessage($assistantMessage);
                $this->messageHistory->addToolResultMessage(
                    $toolResults,
                    $state->answerOnly
                        ? 'Only correct the answer. Call SubmitStructuredResult alone or return valid JSON.'
                        : $retryPolicy->buildMalformedToolRetryInstruction($malformedToolUseFailures, $signatureRetries),
                );
                $this->transcriptLifecycle->persistTurn($assistantMessage, $toolResults);

                return LoopControl::Retry;
            }

            throw new \RuntimeException(
                'Model returned malformed tool input repeatedly: '.implode(
                    '; ',
                    array_map(
                        fn (array $failure): string => $failure['name'].': '.$failure['error'],
                        $malformedToolUseFailures,
                    ),
                ),
            );
        }
        $state->malformedToolInputRetries = [];
        $state->totalMalformedToolInputRetries = 0;
        $state->incompleteResponseRetries = 0;

        $this->messageHistory->addAssistantMessage($assistantMessage);

        $settledInterrupt = false;
        if ($this->toolOrchestrator->hasHumanInterruptsConfigured()) {
            $blocks = array_map(static fn (ToolCall $call): array => $call->toArray(), $toolCalls);
            $review = $this->toolOrchestrator->prepareHumanReview($blocks, $context);
            $toolResults = $review['results'];

            foreach ($review['prepared'] as $index => $block) {
                if (isset($review['actions'][$index])) {
                    continue;
                }
                try {
                    $toolResults[$index] = $this->toolOrchestrator->executePreparedToolBlock(
                        $block,
                        $context,
                        $onToolStart,
                        $onToolComplete,
                    );
                } catch (HumanInterruptException $childInterrupt) {
                    foreach ($blocks as $siblingIndex => $sibling) {
                        if ($siblingIndex === $index || isset($toolResults[$siblingIndex])) {
                            continue;
                        }
                        $toolResults[$siblingIndex] = [
                            'tool_use_id' => $sibling['id'],
                            'content' => 'Deferred because a child agent requires human input; retry after the child resumes.',
                            'is_error' => true,
                        ];
                    }
                    $parentAction = new HumanActionRequest(
                        id: (string) $block['id'],
                        toolName: (string) $block['name'],
                        input: $block['input'] ?? [],
                        description: 'Continue with the resumed child agent result',
                        allowedDecisions: ['respond', 'reject'],
                        agentId: $this->runContext?->agentId,
                    );
                    $parentInterrupt = new HumanInterrupt(
                        id: 'int_'.bin2hex(random_bytes(12)),
                        sessionId: $this->sessionManager->getSessionId(),
                        actions: [$parentAction],
                        createdAt: date('c'),
                        sourceAgentId: $this->runContext?->agentId ?? $this->interruptSourceAgentId,
                        sourceTeam: $this->runContext?->teamName ?? $this->interruptSourceTeam,
                    );
                    $this->sessionManager->recordPendingInterrupt($parentInterrupt->toArray(), [
                        'assistant_message' => $assistantMessage,
                        'blocks' => [$index => $block],
                        'results' => $toolResults,
                        'run_snapshot' => $this->buildRunSnapshot($turnCount),
                        'pending_read_file_state' => $context->getPendingReadFileStateSnapshot(),
                        'pending_user_text' => $this->turnInjections->drainPersistent(),
                        'allowed_tools' => $this->effectiveAllowedTools(),
                        'interrupt_on' => $this->toolOrchestrator->getInterruptOn(),
                        'enable_ask_user' => $this->toolOrchestrator->isAskUserEnabled(),
                        'permission_interrupts' => $this->toolOrchestrator->arePermissionInterruptsEnabled(),
                        'operation' => $this->runContext?->responseSchema !== null ? 'structured' : 'query',
                        'response_schema' => $this->runContext?->responseSchema,
                    ]);
                    $this->sessionManager->recordInterruptParentLink(
                        $childInterrupt->interrupt->sessionId,
                        $childInterrupt->interrupt->id,
                        $parentInterrupt->sessionId,
                        $parentInterrupt->id,
                        $parentAction->id,
                    );
                    throw $childInterrupt;
                }
            }

            if ($review['actions'] !== []) {
                $interrupt = new HumanInterrupt(
                    id: 'int_'.bin2hex(random_bytes(12)),
                    sessionId: $this->sessionManager->getSessionId(),
                    actions: array_values($review['actions']),
                    createdAt: date('c'),
                    sourceAgentId: $this->runContext?->agentId ?? $this->interruptSourceAgentId,
                    sourceTeam: $this->runContext?->teamName ?? $this->interruptSourceTeam,
                );
                $this->sessionManager->recordPendingInterrupt($interrupt->toArray(), [
                    'assistant_message' => $assistantMessage,
                    'blocks' => $review['prepared'],
                    'results' => $toolResults,
                    'run_snapshot' => $this->buildRunSnapshot($turnCount),
                    'pending_read_file_state' => $context->getPendingReadFileStateSnapshot(),
                    'pending_user_text' => $this->turnInjections->drainPersistent(),
                    'allowed_tools' => $this->effectiveAllowedTools(),
                    'interrupt_on' => $this->toolOrchestrator->getInterruptOn(),
                    'enable_ask_user' => $this->toolOrchestrator->isAskUserEnabled(),
                    'permission_interrupts' => $this->toolOrchestrator->arePermissionInterruptsEnabled(),
                    'operation' => $this->runContext?->responseSchema !== null ? 'structured' : 'query',
                    'response_schema' => $this->runContext?->responseSchema,
                ]);

                // Smart/auto HITL: try to settle the batch automatically.
                // Returns the resolved tool results when every action was
                // auto-decided, null when the batch must go to a human
                // (ask mode, escalation, or fail-closed decider error).
                $autoResults = $this->interruptSettlement->settle(
                    $interrupt,
                    $context,
                    $onToolStart,
                    $onToolComplete,
                    $this->workingDirectory,
                    $this->lastUserPrompt ?? '',
                    $this->autoDecisionHandler,
                );
                if ($autoResults === null) {
                    throw new HumanInterruptException($interrupt);
                }
                $toolResults = $autoResults;
                $settledInterrupt = true;
            }

            ksort($toolResults);
            $toolResults = array_values($toolResults);
        } else {
            // Kimi's SSE stream can omit the trailing content_block_stop for the last tool_use block.
            // Reconcile against the finalized assistant message so every tool_use gets a matching tool_result.
            foreach ($toolCalls as $index => $toolCall) {
                $streamingExecutor->onToolBlockReady($toolCall->toArray(), $index);
            }

            // Collect tool results (early-forked safe tools + queued unsafe tools)
            $toolResults = $streamingExecutor->collectResults();
        }

        if ($state->permissionMode !== $this->runContext?->settings->getPermissionMode()) {
            $state->systemPrompt = $this->systemPrompt = $this->contextBuilder->buildSystemPrompt();
        }
        $modelOverride = $this->toolOrchestrator->getActiveSkillModelOverride();
        if ($modelOverride !== null) {
            $this->runContext?->settings->set('model', $modelOverride);
        }

        // Enforce per-message aggregate budget for large results
        $storage = $this->toolOrchestrator->getToolResultStorage();
        if ($storage !== null) {
            $uncompactedToolResults = $toolResults;
            $toolResults = $storage->enforceMessageBudget($toolResults);
            ReadReceiptVisibility::invalidate(
                $toolCalls,
                $uncompactedToolResults,
                $toolResults,
                $context,
            );
        }

        // Feed tool results back, carrying anything owed to the model this turn.
        // A trailing text block is cache-safe: the single breakpoint sits on the
        // penultimate message, and this message has not been sent yet.
        [$injected, $persistentInjection] = $this->turnInjections->drainForTools(
            $turnCount, $this->sessionManager->getSessionId(),
        );
        $this->messageHistory->addToolResultMessage($toolResults, $injected);
        $this->goalVerifier?->noteToolResults($toolResults);
        $context->commitReadReceiptBatch();
        $state->readReceiptBatchCommitted = true;

        // Record transcript
        // Auto-settlement has already persisted the assistant and its tool results.
        if (! $settledInterrupt) {
            $committedReads = $context->getCommittedReadFileStateSnapshot();
            $readDelta = $committedReads !== $this->lastPersistedReadFileState ? $committedReads : [];
            $this->transcriptLifecycle->persistTurn($assistantMessage, $toolResults, $persistentInjection, $readDelta);
            if ($readDelta !== []) {
                $this->lastPersistedReadFileState = $committedReads;
            }
        }

        // Steer waited for this tool batch. It is the next user message,
        // not a block inside the tool result.
        $state->loop->deliverSteers();

        // A tool may hand control back to the host (ExitPlanMode in return mode).
        $requestedTermination = $this->turnInjections->takeTermination();
        if ($requestedTermination !== null) {
            if ($this->reviewSubmission($state->loop, $requestedTermination, $turnCount)) {
                $state->answerOnly = true;

                return LoopControl::Retry;
            }
            $this->hookExecutor?->execute('Stop', [
                'session_id' => $this->sessionManager->getSessionId(),
                'turn' => $turnCount,
            ]);

            return AgentRunOutcome::terminated(
                $requestedTermination['reason'],
                $requestedTermination['text'],
            );
        }

        if ($this->repeatedToolFailureDetector->detect(
            $toolCalls,
            $toolResults,
            $state->lastToolErrorFingerprint,
            $state->identicalToolErrorBatches,
        )) {
            $state->finalizationReason = 'repeated identical tool failure';

            return LoopControl::Limit;
        }

        // Auto-generate session title after first turn
        if (! $this->autoTitleGenerated
            && $this->transcriptLifecycle->persistInitialTitle($state->userInput)) {
            $this->autoTitleGenerated = true;
        }

        return LoopControl::Next;
    }

    private function reviewSubmission(TurnLoop $loop, array $termination, int $turn): bool
    {
        return $termination['reason'] === RunTerminationReason::StructuredResult->value
            && $this->continueAfterAnswer($loop, $termination['text'], $turn, false);
    }

    private function continueAfterAnswer(TurnLoop $loop, string $answer, int $turn, bool $allowTools = true): bool
    {
        if ($loop->deliverFollowUps()) {
            return true;
        }
        $check = $this->goalVerifier?->review($answer, $allowTools && $this->runContext?->responseSchema === null);
        if ($check === null) {
            return false;
        }

        $this->turnInjections->push($check);
        $this->transcriptLifecycle->recordSyntheticUserMessage(
            (string) $this->turnInjections->drain($turn, $this->sessionManager->getSessionId()),
            $this->messageHistory,
        );

        return true;
    }
}
