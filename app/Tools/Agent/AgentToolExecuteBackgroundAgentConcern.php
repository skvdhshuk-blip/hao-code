<?php

namespace HaoCode\Tools\Agent;

use HaoCode\Services\Agent\BackgroundAgentManager;
use HaoCode\Services\Agent\AgentLoopFactory;
use HaoCode\Services\Agent\BackgroundAgentWorker;
use HaoCode\Services\Git\HardenedGitRunner;
use HaoCode\Services\Task\TaskManager;
use HaoCode\Tools\BaseTool;
use HaoCode\Tools\ToolInputSchema;
use HaoCode\Tools\ToolResult;
use HaoCode\Tools\ToolUseContext;

trait AgentToolExecuteBackgroundAgentConcern
{

    private function executeBackgroundAgent(
        string $taskId,
        string $prompt,
        AgentDefinition $agentDef,
        ?string $model,
        ToolUseContext $context,
        ?string $worktreePath = null,
    ): void {
        $subLoop = $this->agentLoopFactory->createIsolated(
            toolFilter: fn(string $toolName) => $agentDef->isToolAllowed($toolName),
            workingDirectory: $worktreePath ?? $context->workingDirectory,
            streamingClient: $context->provider,
            runContext: $context->runContext?->fork(
                workingDirectory: $worktreePath ?? $context->workingDirectory,
                readOnly: $agentDef->readOnly,
                interruptOn: $agentDef->interruptOn,
                agentId: $taskId,
                projectDirectory: $worktreePath,
                backgroundOwnerAgentId: $taskId,
            ),
            afterFork: true,
            readOnly: $agentDef->readOnly,
            parentToolRegistry: $context->toolRegistry,
            parentRunContext: $context->runContext,
            model: $model,
            appendSystemPrompt: $agentDef->systemPrompt,
            omitProjectInstructions: $agentDef->omitClaudeMd,
            agentType: $agentDef->agentType,
            limits: \HaoCode\Services\Agent\RunLimits::turns($agentDef->maxTurns ?? 50),
        );

        (new BackgroundAgentWorker($this->backgroundAgents(), $this->tasks()))->run(
            $subLoop, $taskId, $prompt, $this->backgroundIdleTimeoutSeconds, $this->backgroundPollIntervalMs,
        );
    }

    /**
     * @return array{path: string, branch: string}|ToolResult
     */
    private function createWorktree(string $projectDir): array|ToolResult
    {
        $projectDir = realpath($projectDir) ?: $projectDir;
        $inGit = trim($this->git($projectDir, ['rev-parse', '--is-inside-work-tree'])['stdout']);
        if ($inGit !== 'true') {
            return ToolResult::error("Cannot create worktree: not a git repository.");
        }

        $branch = 'agent-' . bin2hex(random_bytes(4));
        $worktreeDir = $projectDir . '/.claude/worktrees/' . $branch;
        $claudeDir = $projectDir . '/.claude';
        if (is_link($claudeDir)) {
            return ToolResult::error('Cannot create worktree: .claude is a symlink.');
        }

        $worktreeBase = dirname($worktreeDir);
        if (! is_dir($worktreeBase) && ! mkdir($worktreeBase, 0755, true) && ! is_dir($worktreeBase)) {
            return ToolResult::error("Failed to create worktree directory: {$worktreeBase}");
        }

        $created = $this->git($projectDir, [
            '-c',
            'core.hooksPath='.$this->nullDevice(),
            'worktree',
            'add',
            '-b',
            $branch,
            $worktreeDir,
            'HEAD',
        ], 10.0);

        if (!is_dir($worktreeDir)) {
            return ToolResult::error("Failed to create worktree: {$created['stderr']}{$created['stdout']}");
        }

        return ['path' => $worktreeDir, 'branch' => $branch];
    }

    private function finalizeSyncWorktree(
        ToolResult $result,
        string $worktreePath,
        string $worktreeBranch,
    ): ToolResult {
        $outcome = $this->backgroundAgents()->finalizeManagedWorktree($worktreePath, $worktreeBranch);
        if (! $outcome['retained']) {
            return $result;
        }

        $notice = $outcome['notice']
            ?? "Warning: {$outcome['error']} {$worktreePath} (branch: {$worktreeBranch}).";

        return $result
            ->appendOutput("\n\n".$notice)
            ->withMetadata(($result->metadata ?? []) + [
                'worktreePath' => $worktreePath,
                'worktreeBranch' => $worktreeBranch,
                'worktreeRetained' => true,
            ]);
    }

    private function finalizeBackgroundWorktree(string $taskId): void
    {
        $this->backgroundAgents()->finalizeStoredWorktree($taskId);
    }

    private function backgroundAgents(): BackgroundAgentManager
    {
        return $this->backgroundAgentManager
            ?? throw new \LogicException('Background Agent execution requires an injected manager.');
    }

    private function tasks(): TaskManager
    {
        return $this->taskManager
            ?? throw new \LogicException('Background Agent execution requires an injected task manager.');
    }

    /**
     * @param list<string> $args
     * @return array{stdout: string, stderr: string, exitCode: int}
     */
    private function git(string $cwd, array $args, float $timeoutSeconds = 2.0): array
    {
        $result = (new HardenedGitRunner())->runGit($cwd, $args, $timeoutSeconds);

        return [
            'stdout' => $result['stdout'],
            'stderr' => $result['timedOut'] ? 'Git command timed out.' : ($result['truncated'] ? 'Git command output exceeded limit.' : $result['stderr']),
            'exitCode' => $result['exitCode'],
        ];
    }

    private function nullDevice(): string
    {
        return PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
    }
}
