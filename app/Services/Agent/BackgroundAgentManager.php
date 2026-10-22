<?php

namespace HaoCode\Services\Agent;

use HaoCode\Services\Agent\Background\BackgroundAgentCapacity;
use HaoCode\Services\Agent\Background\BackgroundAgentStateMutator;

use HaoCode\Services\Git\HardenedGitRunner;
use HaoCode\Services\Task\TaskManager;
use HaoCode\Support\StateIdentifier;

class BackgroundAgentManager
{
    use BackgroundAgentCapacity;
    use BackgroundAgentStateMutator;

    private const RESULT_LIMIT = 100000;

    private readonly BackgroundAgentLimits $limits;

    private readonly BackgroundAgentStateStore $stateStore;

    private readonly BackgroundAgentProcessReaper $processReaper;

    private bool $processingExitedChildren = false;


    public function __construct(
        private readonly ?string $storagePath = null,
        private readonly ?TaskManager $taskManager = null,
        ?BackgroundAgentLimits $limits = null,
    ) {
        $this->limits = $limits ?? new BackgroundAgentLimits;
        $this->stateStore = new BackgroundAgentStateStore(
            $this->storagePath ?? sys_get_temp_dir().'/haocode_background_agents',
        );
        $this->processReaper = new BackgroundAgentProcessReaper;
    }

    public function delete(string $id): void
    {
        $id = StateIdentifier::backgroundAgentId($id);
        $this->stateStore->withLock($id, LOCK_EX, function () use ($id): void {
            @unlink($this->stateStore->statePath($id));
            @unlink($this->stateStore->mailboxPath($id));
        });
    }

    public function get(string $id): ?array
    {
        $this->reapExitedChildren();
        $id = StateIdentifier::backgroundAgentId($id);

        return $this->stateStore->withLock($id, LOCK_SH, function () use ($id): ?array {
            return $this->stateStore->read($this->stateStore->statePath($id));
        });
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function list(): array
    {
        $this->reapExitedChildren();
        $states = [];

        foreach (glob($this->stateStore->root().'/*.state.json') ?: [] as $path) {
            $file = basename($path);
            $id = substr($file, 0, -strlen('.state.json'));
            try {
                $state = $this->get($id);
            } catch (\InvalidArgumentException) {
                continue;
            }
            if (is_array($state)) {
                $states[] = $state;
            }
        }

        usort($states, fn (array $a, array $b) => ($b['created_at'] ?? 0) <=> ($a['created_at'] ?? 0));

        return $states;
    }

    public function attachProcess(string $id, int $pid): ?array
    {
        $id = StateIdentifier::backgroundAgentId($id);
        $token = bin2hex(random_bytes(16));
        $startTime = $this->processStartTime($pid);
        $state = $this->stateStore->mutate($id, function (array $state) use ($pid, $token, $startTime) {
            if (in_array($state['status'] ?? null, ['completed', 'error', 'dead', 'waiting_for_input'], true)) {
                return $state;
            }

            $state['pid'] = $pid;
            $state['process_start_time'] = $startTime;
            $state['process_token'] = $token;
            if (($state['status'] ?? null) === 'pending') {
                $state['status'] = 'running';
            }

            return $state;
        });

        // A child may persist a terminal state just before it actually exits.
        // Track it even when process metadata is no longer attached so a later
        // non-blocking reap cannot miss that small window.
        $this->processReaper->track($pid, $id, $token);
        $this->reapExitedChildren();

        return $state;
    }

    public function markRunning(string $id): ?array
    {
        return $this->stateStore->mutate($id, function (array $state) {
            $state['status'] = 'running';
            $state['error'] = null;
            $this->clearInterruptState($state);

            return $state;
        });
    }

    public function markWaitingForInput(string $id, \HaoCode\Sdk\HumanInterrupt $interrupt): ?array
    {
        return $this->stateStore->mutate($id, function (array $state) use ($interrupt) {
            $state['status'] = 'waiting_for_input';
            $state['child_session_id'] = $interrupt->sessionId;
            $state['pending_interrupt'] = $interrupt->toArray();
            $state['error'] = null;
            $this->clearProcessState($state);

            return $state;
        });
    }

    public function recordResult(string $id, string $result): ?array
    {
        return $this->stateStore->mutate($id, function (array $state) use ($result) {
            $state['last_result'] = $this->truncate($result, self::RESULT_LIMIT);
            $state['status'] = 'idle';
            $state['error'] = null;
            $this->clearInterruptState($state);

            return $state;
        });
    }

    public function markCompleted(string $id, ?string $result = null): ?array
    {
        return $this->stateStore->mutate($id, function (array $state) use ($result) {
            $state['status'] = 'completed';
            if ($result !== null) {
                $state['last_result'] = $this->truncate($result, self::RESULT_LIMIT);
            }
            $state['error'] = null;
            $this->clearInterruptState($state);
            $this->clearProcessState($state);

            return $state;
        });
    }

    public function markError(string $id, string $error): ?array
    {
        return $this->stateStore->mutate($id, function (array $state) use ($error) {
            $state['status'] = 'error';
            $state['error'] = $this->truncate($error, 4000);
            $this->clearInterruptState($state);
            $this->clearProcessState($state);

            return $state;
        });
    }

    public function markDead(string $id, ?string $error = null): ?array
    {
        return $this->stateStore->mutate($id, function (array $state) use ($error) {
            $state['status'] = 'dead';
            if ($error !== null && ($state['error'] ?? null) === null) {
                $state['error'] = $this->truncate($error, 4000);
            }
            $this->clearInterruptState($state);
            $this->clearProcessState($state);

            return $state;
        });
    }

    /** Refresh a process-backed state and persist a terminal dead status. */
    public function refreshStatus(string $id): ?array
    {
        $this->reapExitedChildren();
        $state = $this->get($id);
        if ($state === null) {
            return null;
        }

        $status = $state['status'] ?? 'unknown';
        $pid = (int) ($state['pid'] ?? 0);
        if ($pid <= 0 || ! in_array($status, ['pending', 'running', 'idle'], true)) {
            return $state;
        }

        $alive = $this->processIsAlive($state);
        if ($alive === null || $alive) {
            return $state;
        }

        return $this->markDead($id, 'Background agent process is no longer running.');
    }

    /**
     * Claim terminal background agents belonging to one owner that were never reported.
     *
     * The claim is the delivery record: `completion_notified_at` is written under the
     * state lock and only agents this call actually stamped are returned, so a result is
     * announced exactly once even when several loops poll the shared state directory.
     *
     * @return list<array<string, mixed>>
     */
    public function claimCompletionNotices(string $ownerRunId): array
    {
        $claimed = [];
        foreach ($this->list() as $state) {
            $id = $state['id'] ?? null;
            if (! is_string($id) || $id === '') {
                continue;
            }
            if (($state['owner_run_id'] ?? null) !== $ownerRunId) {
                continue;
            }
            if (! in_array($state['status'] ?? '', ['completed', 'error', 'dead'], true)) {
                continue;
            }
            if (($state['completion_notified_at'] ?? null) !== null) {
                continue;
            }

            $won = false;
            $updated = $this->stateStore->mutate($id, function (array $current) use (&$won) {
                // Re-check under the lock: another loop may have claimed it since list().
                if (($current['completion_notified_at'] ?? null) !== null) {
                    return $current;
                }
                if (! in_array($current['status'] ?? '', ['completed', 'error', 'dead'], true)) {
                    return $current;
                }
                $current['completion_notified_at'] = time();
                $won = true;

                return $current;
            });

            if ($won && is_array($updated)) {
                $claimed[] = $updated;
            }
        }

        return $claimed;
    }

    /**
     * Record that a result reached the model by some other route (a TaskGet poll),
     * so the completion notice does not repeat it.
     */
    public function markCompletionNoticed(string $id): ?array
    {
        return $this->stateStore->mutate($id, static function (array $state) {
            $state['completion_notified_at'] ??= time();

            return $state;
        });
    }

    public function terminateProcess(string $id, int $signal = 15, int $waitMilliseconds = 1000): bool
    {
        $state = $this->get($id);
        if ($state === null || ! $this->canSignal($state) || ! function_exists('posix_kill')) {
            return false;
        }

        $pid = (int) $state['pid'];
        if (! @posix_kill($pid, $signal)) {
            return false;
        }
        if (! function_exists('pcntl_waitpid')) {
            return true;
        }

        $deadline = microtime(true) + (max(0, $waitMilliseconds) / 1000);
        do {
            $this->reapExitedChildren();
            if (! $this->processReaper->owns($pid)) {
                return true;
            }
            usleep(10_000);
        } while (microtime(true) < $deadline);

        return false;
    }

    public function requestStop(string $id): ?array
    {
        return $this->stateStore->mutate($id, function (array $state) {
            $state['stop_requested'] = true;

            return $state;
        });
    }

    public function isStopRequested(string $id): bool
    {
        return (bool) ($this->get($id)['stop_requested'] ?? false);
    }

    public function finalizeWorktree(
        string $id,
        bool $retained,
        ?string $notice = null,
        ?string $error = null,
    ): ?array {
        return $this->stateStore->mutate($id, function (array $state) use ($retained, $notice, $error): array {
            $state['worktree_retained'] = $retained;
            $state['worktree_cleanup_error'] = $error;
            if (! $retained) {
                $state['worktree_path'] = null;
                $state['worktree_branch'] = null;
            }
            if ($notice !== null) {
                $current = trim((string) ($state['last_result'] ?? ''));
                if (! str_contains($current, $notice)) {
                    $state['last_result'] = $this->truncate(
                        $current === '' ? $notice : $current."\n\n".$notice,
                        self::RESULT_LIMIT,
                    );
                }
            }

            return $state;
        });
    }

    public function finalizeStoredWorktree(string $id): ?array
    {
        $state = $this->get($id);
        if ($state === null) {
            return null;
        }

        $path = $state['worktree_path'] ?? null;
        $branch = $state['worktree_branch'] ?? null;
        if (! is_string($path) || $path === '' || ! is_string($branch) || $branch === '') {
            return $state;
        }

        $outcome = $this->finalizeManagedWorktree($path, $branch);

        return $this->finalizeWorktree(
            $id,
            retained: $outcome['retained'],
            notice: $outcome['notice'],
            error: $outcome['error'],
        );
    }

    /**
     * @return array{retained: bool, notice: string|null, error: string|null}
     * @internal
     */
    public function finalizeManagedWorktree(string $path, string $branch): array
    {
        if (! $this->isManagedWorktree($path, $branch)) {
            return [
                'retained' => true,
                'notice' => null,
                'error' => 'Refused to finalize an invalid managed worktree path.',
            ];
        }

        if (is_dir($path)) {
            if ($this->worktreeHasChanges($path)) {
                return [
                    'retained' => true,
                    'notice' => "Worktree with changes retained at: {$path} (branch: {$branch})",
                    'error' => null,
                ];
            }
        } else {
            $uniqueCommits = $this->branchHasUniqueCommits(dirname($path, 3), $branch);
            if ($uniqueCommits !== false) {
                $reason = $uniqueCommits === true
                    ? 'branch contains commits not present on the parent HEAD'
                    : 'branch history could not be verified safely';

                return [
                    'retained' => true,
                    'notice' => "Worktree directory is missing; branch retained because {$reason}: {$branch}",
                    'error' => null,
                ];
            }
        }

        $parent = dirname($path, 3);
        $removed = $this->git($parent, ['worktree', 'remove', '--force', $path], 10.0);
        $removeCode = $removed['exitCode'];
        if ($removeCode !== 0 && ! is_dir($path)) {
            $this->git($parent, ['worktree', 'prune'], 10.0);
            $removeCode = 0;
        }

        $branchCode = 0;
        if ($removeCode === 0) {
            $branchExists = $this->git($parent, ['show-ref', '--verify', '--quiet', 'refs/heads/'.$branch]);
            if ($branchExists['exitCode'] === 0) {
                $deleted = $this->git($parent, ['branch', '-D', $branch], 10.0);
                $branchCode = $deleted['exitCode'];
            }
        }

        if ($removeCode === 0 && $branchCode === 0) {
            return ['retained' => false, 'notice' => null, 'error' => null];
        }

        return [
            'retained' => true,
            'notice' => null,
            'error' => 'Failed to remove the temporary worktree and branch.',
        ];
    }
}
