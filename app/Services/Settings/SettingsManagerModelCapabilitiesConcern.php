<?php

namespace HaoCode\Services\Settings;

/**
 * Model capability and context-budget accessors for {@see SettingsManager}.
 *
 * @internal
 */
trait SettingsManagerModelCapabilitiesConcern
{
    public function getModelCapabilities(): ?ModelCapabilities
    {
        return $this->resolveProviderConfig()->capabilities;
    }

    public function supportsImages(): bool
    {
        return $this->getModelCapabilities()?->supportsImages ?? true;
    }

    public function supportsTools(): bool
    {
        return $this->getModelCapabilities()?->supportsTools ?? true;
    }

    public function supportsStrictTools(): bool
    {
        return $this->getModelCapabilities()?->supportsStrictTools ?? false;
    }

    /**
     * How many image blocks a request may carry; -1 disables pruning.
     */
    public function getMaxContextImages(): int
    {
        $value = $this->runtimeOverrides['max_context_images']
            ?? $this->runtimeDefault('max_context_images', 20);

        return is_numeric($value) && (int) $value >= -1 ? (int) $value : 20;
    }
}
