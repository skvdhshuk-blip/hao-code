<?php

declare(strict_types=1);

namespace HaoCode\Services\Agent;

use HaoCode\Tools\Bash\BackgroundBashTaskManager;

/**
 * Turn-boundary producer that tells the model about background work that finished.
 *
 * Read terminal results without consuming them. Only a model response to a
 * request containing the notice can acknowledge it. A crash can cause redelivery.
 *
 * @internal
 */
final class BackgroundCompletionNotifier
{
    private const RESULT_CHAR_LIMIT = 8000;

    /** @param \Closure(): ?BackgroundAgentManager $agents Resolved lazily; a text-only run never touches storage. */
    public function __construct(
        private readonly \Closure $agents,
        private readonly bool $watchBash = true,
    ) {}

    public function __invoke(int $completedTurn, string $sessionId, ?TurnInjectionQueue $queue = null): ?string
    {
        $queue ??= new TurnInjectionQueue();
        $items = [...$this->agentNotices($sessionId, $queue), ...$this->bashNotices($sessionId, $queue)];
        if ($items === []) {
            return null;
        }

        return "# Background task updates\n\n".implode("\n", $items)."\n\n"
            .'Ignore repeated notice IDs. Use TaskGet or TaskList for the current '
            .'status of other tasks.';
    }

    /** @return list<string> */
    private function agentNotices(string $sessionId, TurnInjectionQueue $queue): array
    {
        try {
            $manager = ($this->agents)();
            if ($manager === null) {
                return [];
            }
            $pending = $manager->pendingCompletionNotices($sessionId);
        } catch (\Throwable) {
            // A completion notice is a convenience. A failure to read background
            // state must never take down the run that is merely passing by.
            return [];
        }

        $notices = [];
        foreach ($pending as $state) {
            $id = (string) ($state['id'] ?? '');
            $noticeId = $state['notice_id'] ?? null;
            $label = $this->describeAgent($state).' [notice '.($noticeId ?? $id).']';
            $status = (string) ($state['status'] ?? 'completed');

            if ($status === 'completed') {
                $result = $this->trim((string) BackgroundAgentManager::currentResult($state));
                $notice = $result === ''
                    ? "- Background agent {$id}{$label} completed with no output."
                    : "- Background agent {$id}{$label} completed:\n".$this->indent($result);
            } else {
                $error = $this->trim((string) ($state['error'] ?? ''));
                $reason = match ($status) {
                    'dead' => 'stopped unexpectedly',
                    'stopped' => 'was stopped',
                    default => 'failed',
                };
                $notice = $error === ''
                    ? "- Background agent {$id}{$label} {$reason}."
                    : "- Background agent {$id}{$label} {$reason}: {$error}";
            }
            if ($queue->trackDelivery(
                'agent:'.$id,
                $notice,
                static fn () => $manager->markCompletionNoticed($id, $noticeId),
            )) {
                $notices[] = $notice;
            }
        }

        return $notices;
    }

    /** @return list<string> */
    private function bashNotices(string $sessionId, TurnInjectionQueue $queue): array
    {
        if (! $this->watchBash) {
            return [];
        }

        try {
            $harvested = BackgroundBashTaskManager::harvestCompleted($sessionId, consume: false);
        } catch (\Throwable) {
            return [];
        }

        $notices = [];
        foreach ($harvested as $task) {
            $id = $task['taskId'];
            $command = $task['command'];
            $result = $task['result'];
            if ($result === null) {
                $bytes = $task['outputBytes'];
                $notice = "- Background Bash {$id} (`{$command}`) finished with {$bytes} bytes of "
                    ."output; call BashOutput with task_id \"{$id}\" to read it.";
            } else {
                $exitCode = ($result->metadata ?? [])['exitCode'] ?? null;
                $outcome = $result->isError
                    ? 'failed'.(is_int($exitCode) ? " with exit code {$exitCode}" : '')
                    : 'exited with code '.(is_int($exitCode) ? (string) $exitCode : '0');
                $output = $this->trim($result->output);
                $notice = $output === ''
                    ? "- Background Bash {$id} (`{$command}`) {$outcome}, no output."
                    : "- Background Bash {$id} (`{$command}`) {$outcome}:\n".$this->indent($output);
            }
            $inline = $result !== null;
            if ($queue->trackDelivery(
                'bash:'.$id,
                $notice,
                static fn () => BackgroundBashTaskManager::acknowledgeCompletion($id, $inline),
            )) {
                $notices[] = $notice;
            }
        }

        return $notices;
    }

    /** @param array<string, mixed> $state */
    private function describeAgent(array $state): string
    {
        $description = trim((string) ($state['description'] ?? ''));

        return $description === '' ? '' : " (\"{$description}\")";
    }

    private function trim(string $text): string
    {
        $text = trim($text);
        if (mb_strlen($text) <= self::RESULT_CHAR_LIMIT) {
            return $text;
        }

        return mb_substr($text, 0, self::RESULT_CHAR_LIMIT)."\n… (truncated)";
    }

    private function indent(string $text): string
    {
        return '  '.str_replace("\n", "\n  ", $text);
    }
}
