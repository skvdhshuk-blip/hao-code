<?php

declare(strict_types=1);

namespace HaoCode\Sdk\Internal;

use HaoCode\Services\Permissions\PermissionMode;
use HaoCode\Support\Runtime\SdkRuntime;

/** Resolve omitted options once, before the SDK copies a config into an Agent. @internal */
trait AgentSettings
{
    /** @api */
    public readonly string $permissionMode;

    /** @api */
    public readonly bool $thinkingEnabled;

    /** @api */
    public readonly int $thinkingBudget;

    private function resolveSettings(?string $permissionMode, ?bool $thinkingEnabled, ?int $thinkingBudget, ?string $providerType): void
    {
        $this->permissionMode = $permissionMode ?? (string) SdkRuntime::environment('HAOCODE_PERMISSION_MODE', 'default');
        $defaultThinking = strtolower(trim((string) $providerType)) === 'deepseek';
        $this->thinkingEnabled = $thinkingEnabled
            ?? filter_var(SdkRuntime::environment('HAOCODE_THINKING', $defaultThinking), FILTER_VALIDATE_BOOL);
        $this->thinkingBudget = $thinkingBudget ?? (int) SdkRuntime::environment('HAOCODE_THINKING_BUDGET', 10000);

        if (PermissionMode::tryFrom($this->permissionMode) === null) {
            throw new \InvalidArgumentException(
                "permissionMode must be 'default', 'plan', 'accept_edits', or 'bypass_permissions'; got '{$this->permissionMode}'.",
            );
        }
    }
}
