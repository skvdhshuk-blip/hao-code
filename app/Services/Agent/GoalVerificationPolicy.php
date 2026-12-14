<?php

declare(strict_types=1);

namespace HaoCode\Services\Agent;

use HaoCode\Contracts\RunTerminationReason;
use HaoCode\Services\Run\RunStatus;
use HaoCode\Services\Session\SessionManager;

/** Bounded goal checks for a single invocation, including interrupt recovery. @internal */
final class GoalVerificationPolicy
{
    public const MARKER = '[haocode:goal-check]';

    private const RESULT_CHAR_LIMIT = 4000;

    private int $rounds = 0;
    private int $checks = 0;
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
    }

    public function start(SessionManager $sessions): void
    {
        $this->rounds = $this->checks = 0;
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
            'requires_verifier' => $this->verifier !== null,
        ];
    }

    public function record(SessionManager $sessions, string $status): void
    {
        $this->status = $status;
        $sessions->recordEntry(['type' => 'goal_state'] + $this->snapshot());
    }

    /** Only the host can attest success. Each model retry consumes one round. */
    public function review(string $answer, bool $allowTools): ?string
    {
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
        $prompt = $this->instruction($answer, $this->rounds, $allowTools);
        if ($prompt === null) {
            if ($this->verifier === null) {
                $this->status = $this->rounds > 0 ? 'self_reviewed' : 'unverified';
            }

            return null;
        }

        $this->rounds++;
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
            .'Is the goal fully achieved? '
            .($allowTools
                ? 'Use tools to finish any missing work. '
                : 'Use the evidence already collected. Do not perform further business actions. ')
            .'Return the complete final answer in the requested format, including any remaining uncertainty.';
    }
}
