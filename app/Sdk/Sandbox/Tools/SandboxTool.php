<?php

namespace HaoCode\Sdk\Sandbox\Tools;

use HaoCode\Sdk\Sandbox\Backends\FlooSandboxBackend;
use HaoCode\Sdk\Sandbox\SandboxSearchMetadata;
use HaoCode\Sdk\Sandbox\SandboxRuntime;
use HaoCode\Tools\BaseTool;
use HaoCode\Tools\ToolUseContext;

abstract class SandboxTool extends BaseTool
{
    public function __construct(protected readonly SandboxRuntime $runtime) {}

    public function isConcurrencySafe(array $input): bool
    {
        // Floo creates its sandbox lazily. Forking a read can allocate a
        // separate workspace that the parent never sees or terminates.
        return ! ($this->runtime->backend instanceof FlooSandboxBackend)
            && parent::isConcurrencySafe($input);
    }

    protected function resolveRemotePath(string $path, ToolUseContext $context): string
    {
        $path = trim($path);
        if ($path === '') {
            return $this->runtime->config->remoteCwd;
        }
        if (str_starts_with($path, '~/')) {
            $path = '/home/user/'.substr($path, 2);
        } elseif ($path === '~') {
            $path = '/home/user';
        }
        if (! str_starts_with($path, '/')) {
            $path = rtrim($context->workingDirectory, '/').'/'.$path;
        }

        $parts = [];
        foreach (explode('/', $path) as $part) {
            if ($part === '' || $part === '.') {
                continue;
            }
            if ($part === '..') {
                array_pop($parts);
                continue;
            }
            $parts[] = $part;
        }

        return '/'.implode('/', $parts);
    }

    protected function beginSearchMetadata(): void
    {
        SandboxSearchMetadata::begin($this->runtime->backend);
    }

    /** @return array<string, mixed>|null */
    protected function consumeSearchMetadata(): ?array
    {
        return SandboxSearchMetadata::consume($this->runtime->backend);
    }
}
