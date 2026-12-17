<?php

declare(strict_types=1);

namespace HaoCode\Services\Agent;

use HaoCode\Services\Compact\ContextCompactor;
use HaoCode\Services\Cost\CostTracker;
use HaoCode\Services\Hooks\HookExecutor;
use HaoCode\Services\Session\SessionManager;

/** Produces the final no-tools answer after a loop terminal limit. @internal */
final class AgentFinalResponseCoordinator
{
    public function finalize(
        array $systemPrompt,
        ?callable $onTextDelta,
        ?callable $onThinkingDelta,
        ?string $reason,
        int $maxTurns,
        int $maxInputTokens,
        int $lastRunTurns,
        ContextCompactor $compactor,
        MessageHistory $history,
        QueryEngine $queryEngine,
        ContextBuilder $contextBuilder,
        CostTracker $costTracker,
        AgentTranscriptLifecycle $transcript,
        ?HookExecutor $hooks,
        SessionManager $sessions,
        callable $isCancelled,
        callable $recordContextSize,
        ?int $maxImages = null,
        ?callable $continueAfterAnswer = null,
    ): AgentRunOutcome {
        do {
            if ($costTracker->shouldStop()) {
                return AgentRunOutcome::budgetExhausted($costTracker->getSummary());
            }
            if ($isCancelled()) {
                return AgentRunOutcome::cancelled();
            }
            $finalPrompt = [
                'role' => 'user',
                'content' => $reason === 'repeated identical tool failure'
                    ? 'The same tool failure has repeated several times. Do not call tools. Return the best final answer now using the evidence already collected, and state any remaining uncertainty.'
                    : 'The tool-turn limit has been reached. Do not call tools. Return the best final answer now using the evidence already collected, and state any remaining uncertainty.',
            ];
            $messages = $history->getMessagesForApi($maxImages);
            $messages[] = $finalPrompt;
            $estimated = ContextBudget::estimateTokens($systemPrompt, $messages, []);
            if ($estimated > $maxInputTokens) {
                $compactor->microCompact($history);
                $messages = $history->getMessagesForApi($maxImages);
                $messages[] = $finalPrompt;
                $estimated = ContextBudget::estimateTokens($systemPrompt, $messages, []);
            }
            if ($estimated > $maxInputTokens) {
                $compactor->compact($history);
                if ($costTracker->shouldStop()) {
                    return AgentRunOutcome::budgetExhausted($costTracker->getSummary());
                }
                $messages = $history->getMessagesForApi($maxImages);
                $messages[] = ['role' => 'user', 'content' =>
                    'Return the final answer now without tools, using the retained evidence.'];
                if (ContextBudget::estimateTokens($systemPrompt, $messages, []) > $maxInputTokens) {
                    $compactor->emergencyCompact($history);
                    $messages = $history->getMessagesForApi($maxImages);
                    $messages[] = ['role' => 'user', 'content' =>
                        'Return a concise final answer now without tools, using the retained evidence previews.'];
                }
                $estimated = ContextBudget::estimateTokens($systemPrompt, $messages, []);
                if ($estimated > $maxInputTokens) {
                    throw new \RuntimeException(
                        'Estimated model input exceeds the safe context budget after emergency compaction '
                        .sprintf('(estimated %d tokens; safe limit %d). ', $estimated, $maxInputTokens)
                        .'The estimate includes system instructions, conversation history, and advertised tools. '
                        .'Reduce the user input, project instructions, or advertised tools.',
                    );
                }
            }
            $processor = $queryEngine->query(
                systemPrompt: $systemPrompt,
                messages: $messages,
                onTextDelta: $onTextDelta,
                onThinkingDelta: $onThinkingDelta,
                shouldAbort: $isCancelled,
                toolsOverride: [],
                telemetrySystemPrompt: $contextBuilder->getTelemetrySystemPrompt(),
                telemetryMessages: $history->getTelemetryMessagesForApi(),
            );
            $input = $costTracker->recordResponse($processor->usage(), $processor->getModel());
            if ($isCancelled()) {
                return AgentRunOutcome::cancelled();
            }
            $recordContextSize($input, $messages);
            if ($costTracker->shouldStop()) {
                return AgentRunOutcome::budgetExhausted($costTracker->getSummary());
            }
            $assistant = $processor->toAssistantMessage();
            $history->addAssistantMessage($assistant);
            $transcript->persistTurn($assistant, []);
            $answer = trim($processor->getAccumulatedText());
        } while ($continueAfterAnswer !== null && $continueAfterAnswer($answer));

        $hooks?->execute('Stop', [
            'session_id' => $sessions->getSessionId(),
            'turn' => $lastRunTurns,
        ]);
        $text = $answer !== ''
            ? $answer
            : ($reason === 'repeated identical tool failure'
                ? 'Stopped after repeated identical tool failures without a final answer.'
                : "Reached maximum turn limit ({$maxTurns}) without a final answer.");

        return AgentRunOutcome::turnLimit(
            $text,
            $reason === 'repeated identical tool failure',
        );
    }
}
