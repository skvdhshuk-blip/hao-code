<?php

declare(strict_types=1);

namespace HaoCode\Services\Agent;

use HaoCode\Contracts\RunTerminationReason;
use HaoCode\Services\Run\RunStatus;
use HaoCode\Services\Session\SessionManager;

/**
 * Goal checks for a single invocation, including interrupt recovery.
 *
 * For a model self-review with tools available, the round allowance bounds
 * consecutive checks without progress: a successful tool result between two
 * checks resets that count, so a model that keeps working is checked again
 * instead of stopping after its first progress report. maxTurns and the cost
 * budget still bound the run. Host verification and answer-only reviews keep a
 * fixed allowance.
 *
 * @internal
 */
final class GoalVerificationPolicy
{
    public const MARKER = '[haocode:goal-check]';

    private const RESULT_CHAR_LIMIT = 4000;

    private int $rounds = 0;
    private int $checks = 0;
    private int $stalled = 0;
    private bool $progressed = false;
    private string $status = 'active';

    /** @param (\Closure(string, string): (bool|string))|null $verifier */
    public function __construct(
        private readonly string $goal,
        private readonly int $maxRounds = 1,
        private readonly ?\Closure $verifier = null,
        ?array $snapshot = null,
    ) {
        if (($snapshot['requires_verifier'] ?? false) && $verifier === null) {
            throw new \InvalidArgumentException('Restore the goalVerifier callback before resuming this goal.');
        }
        $this->rounds = (int) ($snapshot['rounds_used'] ?? 0);
        $this->checks = (int) ($snapshot['checks'] ?? 0);
        // Older checkpoints only stored the total, which is the conservative count.
        $this->stalled = (int) ($snapshot['stalled_rounds'] ?? $this->rounds);
    }

    public function start(SessionManager $sessions): void
    {
        $this->rounds = $this->checks = $this->stalled = 0;
        $this->progressed = false;
        $this->record($sessions, 'active');
    }

    /** @return array<string, string|int|bool> */
    public function snapshot(): array
    {
        return [
            'goal' => $this->goal,
            'status' => $this->status,
            'rounds_used' => $this->rounds,
            'verification_rounds' => $this->maxRounds,
            'checks' => $this->checks,
            'stalled_rounds' => $this->stalled,
            'requires_verifier' => $this->verifier !== null,
        ];
    }

    public function record(SessionManager $sessions, string $status): void
    {
        $this->status = $status;
        $sessions->recordEntry(['type' => 'goal_state'] + $this->snapshot());
    }

    /** A batch with at least one successful tool result counts as progress. */
    public function noteToolResults(array $results): void
    {
        foreach ($results as $result) {
            if (is_array($result) && ! ($result['is_error'] ?? false)) {
                $this->progressed = true;

                return;
            }
        }
    }

    /** Only the host can attest success. A self-review without progress since the last check consumes a round. */
    public function review(string $answer, bool $allowTools): ?string
    {
        if ($this->progressed && $allowTools && $this->verifier === null) {
            $this->stalled = 0;
        }
        $this->progressed = false;
        $feedback = null;
        if ($this->verifier !== null) {
            $this->checks++;
            $verdict = ($this->verifier)($this->goal, $answer);
            if ($verdict === true) {
                $this->status = 'verified';

                return null;
            }
            if (! is_string($verdict) && $verdict !== false) {
                throw new \UnexpectedValueException('goalVerifier must return true, false, or feedback text.');
            }
            $this->status = 'unmet';
            $feedback = is_string($verdict) ? trim($verdict) : '';
        }
        $used = $allowTools && $this->verifier === null ? $this->stalled : $this->rounds;
        $prompt = $this->instruction($answer, $used, $allowTools);
        if ($prompt === null) {
            if ($this->verifier === null) {
                $this->status = $this->rounds > 0 ? 'self_reviewed' : 'unverified';
            }

            return null;
        }

        $this->rounds++;
        $this->stalled++;
        if ($this->verifier === null) {
            $this->checks++;
        } else {
            $prompt .= "\nHost verification failed. ".mb_substr($feedback, 0, self::RESULT_CHAR_LIMIT);
        }

        return $prompt;
    }

    public function finish(SessionManager $sessions, AgentRunOutcome $outcome): AgentRunOutcome
    {
        if ($outcome->status === RunStatus::Cancelled
            || $outcome->terminationReason === RunTerminationReason::PlanReady
            || $this->status === 'active') {
            $this->status = 'stopped';
        } elseif ($this->status === 'unmet') {
            $outcome = new AgentRunOutcome($outcome->text, RunStatus::Failed, RunTerminationReason::GoalUnmet);
        }
        $this->record($sessions, $this->status);

        return $outcome;
    }

    /** Returns null once the allowance is spent, so the run can finish. */
    public function instruction(string $finalText, int $roundsUsed, bool $allowTools = true): ?string
    {
        if ($roundsUsed >= $this->maxRounds) {
            return null;
        }

        $result = trim($finalText);
        if (mb_strlen($result) > self::RESULT_CHAR_LIMIT) {
            $result = mb_substr($result, 0, self::RESULT_CHAR_LIMIT)."\n… (truncated)";
        }

        return self::MARKER."\n"
            ."# Goal check\n\n"
            ."The goal for this run was:\n<goal>\n{$this->goal}\n</goal>\n\n"
            ."Your last response was:\n<result>\n{$result}\n</result>\n\n"
            .'Is the goal fully achieved, with evidence such as file contents, command output or test results? '
            .($allowTools
                ? 'If any part is unfinished or unverified, continue the work now by calling tools. '
                    .'Do not describe next steps or summarize progress instead of doing them. '
                    .'Only when the goal is achieved, or blocked by something only the user can resolve, '
                : 'Use the evidence already collected. Do not perform further business actions. ')
            .'Return the complete final answer in the requested format, including any remaining uncertainty or blocker.';
    }
}
