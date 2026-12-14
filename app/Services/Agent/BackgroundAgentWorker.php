<?php

declare(strict_types=1);

namespace HaoCode\Services\Agent;

use HaoCode\Contracts\RunTerminationReason;
use HaoCode\Sdk\HumanInterruptException;
use HaoCode\Services\Task\TaskManager;

/** Runs one mailbox in its owning child process, for both Agent and TeamCreate. @internal */
final class BackgroundAgentWorker
{
    public function __construct(
        private readonly BackgroundAgentManager $agents,
        private readonly TaskManager $tasks,
    ) {}

    public function run(AgentLoop $loop, string $id, string $prompt, int $idleSeconds, int $pollMs): void
    {
        $loop->appendEventPump(function () use ($loop, $id): void {
            if ($this->agents->isStopRequested($id)) {
                $loop->abort();
            }
        });
        $started = $this->agents->markRunning($id, getmypid());
        if (($started['status'] ?? null) !== 'running') {
            return;
        }
        $reason = RunTerminationReason::Normal;
        $idleSince = time();

        while (true) {
            if ($this->agents->isStopRequested($id)) {
                $this->agents->finish($id, RunTerminationReason::Cancelled);
                $this->tasks->stop($id);

                return;
            }

            if ($prompt !== null) {
                $this->tasks->transition($id, ['pending', 'in_progress'], 'in_progress', 'Processing instruction.');
                try {
                    $result = (new AgentInvocation($prompt))->invoke($loop);
                } catch (HumanInterruptException $e) {
                    $this->agents->markWaitingForInput($id, $e->interrupt);
                    $this->tasks->update($id, 'in_progress', 'Waiting for human input.');
                    throw $e;
                }

                $reason = $result->terminationReason;
                $state = $this->agents->recordResult($id, $result->text, $reason);
                if ($state === null) {
                    return;
                }
                $preview = mb_substr($result->text, 0, 4000);
                if (! AgentRunOutcome::succeeded($reason)) {
                    $status = $reason === RunTerminationReason::Cancelled ? 'stopped' : 'failed';
                    $this->tasks->update($id, $status, $reason->value.': '.$preview);

                    return;
                }
                $this->tasks->update($id, 'in_progress', $preview);
                $idleSince = time();
                $prompt = null;
            }

            $message = $this->agents->popNextMessage($id);
            if ($message !== null) {
                $header = 'Follow-up from '.($message['from'] ?? 'controller');
                if (! empty($message['summary'])) {
                    $header .= " ({$message['summary']})";
                }
                $prompt = $header.":\n".trim($message['message']);

                continue;
            }

            if (time() - $idleSince >= max(30, $idleSeconds)) {
                $state = $this->agents->finish($id, $reason, onlyIfIdle: true);
                if ($state === null || $state['status'] === 'completed') {
                    $this->tasks->transition($id, ['in_progress'], 'completed');

                    return;
                }

                continue;
            }

            usleep(max(100, $pollMs) * 1000);
        }
    }
}
