<?php

declare(strict_types=1);

namespace HaoCode\Sdk\Sandbox;

use HaoCode\Contracts\ToolInterface;
use HaoCode\Tools as Host;

/** Base tool declarations are available before the container or a sandbox exists. @internal */
final class SandboxToolPolicy
{
    /**
     * @param class-string<ToolInterface> $hostClass
     * @param class-string<Tools\SandboxTool>|null $replacementClass
     */
    private function __construct(
        public readonly string $hostClass,
        public readonly bool $hostOnly,
        public readonly ?string $replacementClass,
    ) {}

    /** @return array<string, self> */
    public static function builtins(): array
    {
        // Preserve tool order in prompts. Cron tools have no production execution driver.
        static $builtins;

        return $builtins ??= [
            'Bash' => self::replace(Host\Bash\BashTool::class, Tools\SandboxBashTool::class),
            'BashOutput' => self::shared(Host\Bash\BashOutputTool::class),
            'Read' => self::replace(Host\FileRead\FileReadTool::class, Tools\SandboxReadTool::class),
            'Edit' => self::hostOnly(Host\FileEdit\FileEditTool::class),
            'apply_patch' => self::hostOnly(Host\FileEdit\ApplyPatchTool::class),
            'Write' => self::replace(Host\FileWrite\FileWriteTool::class, Tools\SandboxWriteTool::class),
            'Glob' => self::replace(Host\Glob\GlobTool::class, Tools\SandboxGlobTool::class),
            'Grep' => self::replace(Host\Grep\GrepTool::class, Tools\SandboxGrepTool::class),
            'TodoWrite' => self::shared(Host\TodoWrite\TodoWriteTool::class),
            'WebFetch' => self::shared(Host\WebFetch\WebFetchTool::class),
            'WebSearch' => self::shared(Host\WebSearch\WebSearchTool::class),
            'Agent' => self::hostOnly(Host\Agent\AgentTool::class),
            'SendMessage' => self::hostOnly(Host\Agent\SendMessageTool::class),
            'Skill' => self::shared(Host\Skill\SkillTool::class),
            'LSP' => self::hostOnly(Host\Lsp\LspTool::class),
            'NotebookEdit' => self::hostOnly(Host\Notebook\NotebookEditTool::class),
            'EnterPlanMode' => self::shared(Host\PlanMode\EnterPlanModeTool::class),
            'ExitPlanMode' => self::shared(Host\PlanMode\ExitPlanModeTool::class),
            'Config' => self::shared(Host\Config\ConfigTool::class),
            'EnterWorktree' => self::hostOnly(Host\Worktree\EnterWorktreeTool::class),
            'ExitWorktree' => self::hostOnly(Host\Worktree\ExitWorktreeTool::class),
            'TaskCreate' => self::shared(Host\Task\TaskCreateTool::class),
            'TaskGet' => self::shared(Host\Task\TaskGetTool::class),
            'TaskList' => self::shared(Host\Task\TaskListTool::class),
            'TaskUpdate' => self::shared(Host\Task\TaskUpdateTool::class),
            'TaskStop' => self::shared(Host\Task\TaskStopTool::class),
            'TeamCreate' => self::shared(Host\Team\TeamCreateTool::class),
            'TeamAwait' => self::shared(Host\Team\TeamAwaitTool::class),
            'TeamCollect' => self::shared(Host\Team\TeamCollectTool::class),
            'TeamList' => self::shared(Host\Team\TeamListTool::class),
            'TeamDelete' => self::shared(Host\Team\TeamDeleteTool::class),
            'ToolSearch' => self::shared(Host\ToolSearch\ToolSearchTool::class),
            'MemoryRead' => self::shared(Host\Memory\MemoryReadTool::class),
            'Sleep' => self::shared(Host\Sleep\SleepTool::class),
        ];
    }

    private static function shared(string $hostClass): self
    {
        return new self($hostClass, false, null);
    }

    private static function hostOnly(string $hostClass): self
    {
        return new self($hostClass, true, null);
    }

    private static function replace(string $hostClass, string $replacementClass): self
    {
        return new self($hostClass, false, $replacementClass);
    }

    /** @return list<string> */
    public static function hostOnlyToolNames(): array
    {
        return array_keys(array_filter(self::builtins(), static fn (self $tool): bool => $tool->hostOnly));
    }

    public static function isHostOnly(string $toolName): bool
    {
        return self::builtins()[$toolName]->hostOnly ?? false;
    }

    public static function isReplacement(string $toolName): bool
    {
        return isset(self::builtins()[$toolName]->replacementClass);
    }

    public static function requiresExplicitSelection(string $name): bool
    {
        // MCP tools and their resource readers run on the host.
        return str_starts_with($name, 'mcp__')
            || in_array($name, ['ListMcpResourcesTool', 'ReadMcpResourceTool'], true);
    }

    public static function unavailableReason(string $name, SandboxConfig $sandbox): ?string
    {
        if (self::isHostOnly($name)) {
            return "Tool {$name} is host-only and cannot run while sandbox mode is active.";
        }
        if ($name === 'Bash' && ! $sandbox->enablesBash()) {
            return "Tool Bash requires sandbox mode \"full\"; current mode is \"{$sandbox->mode}\".";
        }

        return null;
    }
}
