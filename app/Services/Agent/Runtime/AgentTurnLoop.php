<?php

namespace HaoCode\Services\Agent\Runtime;

use HaoCode\Contracts\RunTerminationReason;
use HaoCode\Services\Agent\AgentRunOutcome;
use HaoCode\Services\Agent\ContextBudget;
use HaoCode\Services\Agent\ReadReceiptVisibility;
use HaoCode\Services\Agent\StreamingToolExecutor;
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
        $retryPolicy = $this->responseRetryPolicy();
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
        $turnCount = 0;
        $malformedToolInputRetries = [];
        $totalMalformedToolInputRetries = 0;
        $incompleteResponseRetries = 0;
        $answerOnly = $this->forceNoTools;
        if ($userInput === null && ($termination = $this->turnInjections->takeTermination()) !== null) {
            if (! $this->reviewSubmission($termination, $turnCount)) {
                return AgentRunOutcome::terminated($termination['reason'], $termination['text']);
            }
            $answerOnly = true;
        }
        $lastToolErrorFingerprint = null;
        $identicalToolErrorBatches = 0;
        $finalizationReason = null;
        $systemPrompt = $this->systemPrompt ??= $this->contextBuilder->buildSystemPrompt();
        while ($turnCount < $this->maxTurns && ! $this->isCancellationRequested()) {
            if ($this->eventPump !== null) {
                ($this->eventPump)();
            }
            // A steer that arrived between turns is its own user message,
            // never a suffix on the previous tool result.
            $this->absorbSteeredUserText();
            if ($this->isCancellationRequested()) {
                return AgentRunOutcome::cancelled();
            }
            if ($this->costTracker->shouldStop()) {
                return AgentRunOutcome::budgetExhausted($this->costTracker->getSummary());
            }
            $this->synchronizeRuntimeContextBudget();
            $turnCount++;
            if ($turnCount > $this->lastRunTurns) {
                $this->lastRunTurns = $turnCount;
                if ($onTurnStart) {
                    $onTurnStart($turnCount);
                }
            }
            // 1. Auto-compact if context is getting large.
            // Use $lastTurnInputTokens (size of the most recent API call's context), NOT
            // $totalInputTokens (cumulative across all turns). Cumulative tokens only grow,
            // so once the threshold is crossed the auto-compact would otherwise fire on
            // every subsequent turn — even after compaction has already cut the context.
            if ($this->contextCompactor->shouldAutoCompact($this->lastTurnInputTokens)) {
                $this->contextCompactor->compact($this->messageHistory);
                if ($this->costTracker->shouldStop()) {
                    return AgentRunOutcome::budgetExhausted($this->costTracker->getSummary());
                }
            } elseif ($this->contextCompactor->shouldMicroCompact($this->lastTurnInputTokens)) {
                $this->contextCompactor->microCompact($this->messageHistory);
            }
            // 2. Build the request from the turn-stable system prompt and current history.
            $messages = $this->messageHistory->getMessagesForApi($this->maxContextImages());
            $activeTools = $this->supportsTools()
                ? ($answerOnly ? $this->structuredOnlyApiTools() : $this->getActiveSkillApiTools())
                : [];
            $estimatedTokens = ContextBudget::estimateTokens(
                $systemPrompt,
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
                    $systemPrompt,
                    $messages,
                    $activeTools,
                );
                if ($estimatedTokens > $this->maxEstimatedInputTokens) {
                    $this->contextCompactor->emergencyCompact($this->messageHistory);
                    $messages = $this->messageHistory->getMessagesForApi($this->maxContextImages());
                    $estimatedTokens = ContextBudget::estimateTokens(
                        $systemPrompt,
                        $messages,
                        $activeTools,
                    );
                    if ($estimatedTokens > $this->maxEstimatedInputTokens) {
                        $this->throwContextBudgetExceeded($estimatedTokens);
                    }
                }
            }
            $permissionMode = $this->runContext?->settings->getPermissionMode();
            // 3. Set up streaming tool executor for early tool execution
            $streamingExecutor = new StreamingToolExecutor(
                toolOrchestrator: $this->toolOrchestrator,
                toolRegistry: $this->toolRegistry,
                cancellationToken: $this->cancellationToken,
                disableEarlyExecution: $answerOnly || $this->runContext?->responseSchema !== null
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
            $streamingExecutor->setContext($context, $onToolStart, $onToolComplete);
            $context->beginReadReceiptBatch();
            $readReceiptBatchCommitted = false;

            try {
                // 4. Call Anthropic API with streaming — tools execute as they arrive
                $processor = $this->queryEngine->query(
                    systemPrompt: $systemPrompt,
                    messages: $messages,
                    onTextDelta: $onTextDelta,
                    onToolBlockComplete: fn (array $block, int $index) => $this->isCancellationRequested() ? null : $streamingExecutor->onToolBlockReady($block, $index),
                    onThinkingDelta: $onThinkingDelta,
                    shouldAbort: function (): bool {
                        $this->runSteer->poll();

                        return $this->cancellationToken->isCancelled()
                            || $this->runSteer->isPreemptRequested();
                    },
                    toolsOverride: $activeTools,
                    telemetrySystemPrompt: $this->contextBuilder->getTelemetrySystemPrompt(),
                    telemetryMessages: $this->messageHistory->getTelemetryMessagesForApi(),
                );

                $this->lastTurnInputTokens = $this->costTracker->recordResponse(
                    $processor->getUsage(),
                    $processor->getModel(),
                );
                if ($this->isCancellationRequested()) {
                    $streamingExecutor->cleanup();

                    return AgentRunOutcome::cancelled();
                }

                if (! $this->runSteer->isPreemptRequested()) {
                    $this->turnInjections->acknowledge($messages);
                }
                if ($this->costTracker->shouldStop()) {
                    $streamingExecutor->cleanup();

                    return AgentRunOutcome::budgetExhausted($this->costTracker->getSummary());
                }

                $assistantMessage = $processor->toAssistantMessage();
                $toolCalls = $processor->getIndexedToolCalls();
                $stopReason = $processor->getStopReason();

                // 6. Check if we need to execute tools
                if ($toolCalls === []) {
                    // Preempt drops the partial reply. It is not replayed.
                    if (! $this->isCancellationRequested() && $this->runSteer->isPreemptRequested()) {
                        $this->absorbSteeredUserText();
                        $turnCount--;

                        continue;
                    }
                    $skipIncompleteAssistantHistory = $retryPolicy
                        ->shouldSkipIncompleteAssistantHistory($assistantMessage);
                    if ($retryPolicy->shouldRetryIncompleteAssistantResponse(
                        $processor,
                        $assistantMessage,
                        $stopReason,
                        $incompleteResponseRetries,
                        $this->maxIncompleteResponseRetries,
                    )) {
                        $incompleteResponseRetries++;
                        if (! $skipIncompleteAssistantHistory
                            && $retryPolicy->assistantMessageHasVisibleContent($assistantMessage)) {
                            $this->messageHistory->addAssistantMessage($assistantMessage);
                            $this->transcriptLifecycle->persistTurn($assistantMessage, []);
                        }
                        $this->messageHistory->addUserMessage(
                            $retryPolicy->buildIncompleteResponseRetryInstruction(
                                $stopReason,
                                $incompleteResponseRetries,
                                $skipIncompleteAssistantHistory,
                            ),
                        );
                        $turnCount--;

                        continue;
                    }

                    if (! $retryPolicy->assistantMessageHasTextContent($assistantMessage)) {
                        $streamingExecutor->cleanup();

                        throw new \RuntimeException(
                            "Model returned an empty final response after {$incompleteResponseRetries} retries.",
                        );
                    }

                    $incompleteResponseRetries = 0;
                    $this->messageHistory->addAssistantMessage($assistantMessage);
                    $this->transcriptLifecycle->persistTurn($assistantMessage, []);

                    if ($this->continueAfterAnswer($processor->getAccumulatedText(), $turnCount)) {
                        $answerOnly = $answerOnly || $this->runContext?->responseSchema !== null;
                        $turnCount--;

                        continue;
                    }

                    $this->hookExecutor?->execute('Stop', [
                        'session_id' => $this->sessionManager->getSessionId(),
                        'turn' => $turnCount,
                    ]);

                    return AgentRunOutcome::normal($processor->getAccumulatedText());
                }

                $malformedToolUseFailures = $retryPolicy
                    ->findMalformedToolUseFailures($toolCalls, $context, $answerOnly);
                if ($malformedToolUseFailures !== []) {
                    $streamingExecutor->cleanup();
                    // Even an invalid submission ends the business-action phase.
                    if ($this->runContext?->responseSchema !== null
                        && in_array(SubmitStructuredResultTool::NAME, array_column($toolCalls, 'name'), true)) {
                        $answerOnly = true;
                    }

                    $failureSignature = $retryPolicy
                        ->malformedFailureSignature($malformedToolUseFailures);
                    $signatureRetries = $malformedToolInputRetries[$failureSignature] ?? 0;

                    if ($signatureRetries < $this->maxMalformedToolInputRetries
                        && $totalMalformedToolInputRetries < $this->maxTotalMalformedToolInputRetries) {
                        $signatureRetries++;
                        $totalMalformedToolInputRetries++;
                        $malformedToolInputRetries[$failureSignature] = $signatureRetries;
                        $assistantMessage = $retryPolicy->sanitizeMalformedToolAssistantMessage(
                            $assistantMessage,
                            $malformedToolUseFailures,
                        );
                        $toolResults = $retryPolicy
                            ->buildMalformedToolRetryResults($malformedToolUseFailures, $answerOnly);
                        $this->messageHistory->addAssistantMessage($assistantMessage);
                        $this->messageHistory->addToolResultMessage(
                            $toolResults,
                            $answerOnly
                                ? 'Only correct the answer. Call SubmitStructuredResult alone or return valid JSON.'
                                : $retryPolicy->buildMalformedToolRetryInstruction($malformedToolUseFailures, $signatureRetries),
                        );
                        $this->transcriptLifecycle->persistTurn($assistantMessage, $toolResults);
                        $turnCount--;

                        continue;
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
                $malformedToolInputRetries = [];
                $totalMalformedToolInputRetries = 0;
                $incompleteResponseRetries = 0;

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

                // 7. Collect tool results (early-forked safe tools + queued unsafe tools)
                $toolResults = $streamingExecutor->collectResults();
                }

                if ($permissionMode !== $this->runContext?->settings->getPermissionMode()) {
                    $systemPrompt = $this->systemPrompt = $this->contextBuilder->buildSystemPrompt();
                }
                $modelOverride = $this->toolOrchestrator->getActiveSkillModelOverride();
                if ($modelOverride !== null) {
                    $this->runContext?->settings->set('model', $modelOverride);
                }

                // 7b. Enforce per-message aggregate budget for large results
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

                // 8. Feed tool results back, carrying anything owed to the model this turn.
                // A trailing text block is cache-safe: the single breakpoint sits on the
                // penultimate message, and this message has not been sent yet.
                [$injected, $persistentInjection] = $this->turnInjections->drainForTools(
                    $turnCount, $this->sessionManager->getSessionId(),
                );
                $this->messageHistory->addToolResultMessage($toolResults, $injected);
                $context->commitReadReceiptBatch();
                $readReceiptBatchCommitted = true;

                // 9. Record transcript
                // Auto-settlement has already persisted the assistant and its tool results.
                if (! $settledInterrupt) {
                    $this->transcriptLifecycle->persistTurn($assistantMessage, $toolResults, $persistentInjection);
                }

                // Steer waited for this tool batch. It is the next user message,
                // not a block inside the tool result.
                $this->absorbSteeredUserText();

                // 9b. A tool may hand control back to the host (ExitPlanMode in return mode).
                $requestedTermination = $this->turnInjections->takeTermination();
                if ($requestedTermination !== null) {
                    if ($this->reviewSubmission($requestedTermination, $turnCount)) {
                        $answerOnly = true;
                        $turnCount--;

                        continue;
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
                    $lastToolErrorFingerprint,
                    $identicalToolErrorBatches,
                )) {
                    $finalizationReason = 'repeated identical tool failure';
                    $turnCount = $this->maxTurns;
                    break;
                }

                // 10. Auto-generate session title after first turn
                if (! $this->autoTitleGenerated
                    && $this->transcriptLifecycle->persistInitialTitle($userInput)) {
                    $this->autoTitleGenerated = true;
                }
            } finally {
                if (! $readReceiptBatchCommitted) {
                    $context->discardReadReceiptBatch();
                }
                // Generator abandonment aborts the loop before force-closing
                // its SDK streaming Fiber. In that cancellation path, reap
                // resources silently because completion callbacks suspend the
                // Fiber to yield messages. Ordinary failures still emit the
                // terminal aborted tool result before surfacing the error.
                $streamingExecutor->cleanup(notifyCompletion: ! $this->isCancellationRequested());
            }
        }

        if ($this->isCancellationRequested()) {
            return AgentRunOutcome::cancelled();
        }

        $this->synchronizeRuntimeContextBudget();

        return $this->finalResponseCoordinator->finalize(
            $systemPrompt,
            $onTextDelta,
            $onThinkingDelta,
            $finalizationReason,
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
                $this->lastTurnInputTokens = $input;
                $this->turnInjections->acknowledge($messages);
            },
            $this->maxContextImages(),
            fn (string $text): bool => $this->continueAfterAnswer($text, $turnCount, false),
        );
    }

    private function reviewSubmission(array $termination, int $turn): bool
    {
        return $termination['reason'] === RunTerminationReason::StructuredResult->value
            && $this->continueAfterAnswer($termination['text'], $turn, false);
    }

    private function continueAfterAnswer(string $answer, int $turn, bool $allowTools = true): bool
    {
        if ($this->absorbFollowUpUserText()) {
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

    /**
     * Take steered text as its own user message. Clears the preempt flag.
     */
    private function absorbSteeredUserText(): bool
    {
        $this->runSteer->poll();
        $text = $this->runSteer->drainSteers();
        $this->runSteer->takePreempt();
        if ($text === null) {
            return false;
        }
        $this->transcriptLifecycle->recordSyntheticUserMessage($text, $this->messageHistory);

        return true;
    }

    /**
     * Take a queued follow-up only when the run would otherwise end.
     */
    private function absorbFollowUpUserText(): bool
    {
        $steered = $this->absorbSteeredUserText();
        $this->runSteer->poll();
        $queued = $this->runSteer->drainQueue();
        if ($queued !== null) {
            $this->transcriptLifecycle->recordSyntheticUserMessage($queued, $this->messageHistory);
        }

        return $steered || $queued !== null;
    }
}
