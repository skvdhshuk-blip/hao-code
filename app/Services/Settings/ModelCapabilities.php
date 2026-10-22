<?php

namespace HaoCode\Services\Settings;

/**
 * What a model can do, independent of which wire format serves it.
 *
 * Resolved from {@see ModelCatalog}; an explicit configuration value always
 * wins over these facts.
 *
 * @internal
 */
final class ModelCapabilities
{
    /**
     * @param  list<string>  $reasoningEfforts
     */
    public function __construct(
        public readonly string $model,
        public readonly int $contextWindow,
        public readonly int $maxOutputTokens,
        public readonly bool $supportsImages,
        public readonly bool $supportsTools,
        public readonly bool $supportsStrictTools = false,
        public readonly array $reasoningEfforts = [],
        public readonly ?string $defaultReasoningEffort = null,
        public readonly string $source = 'catalog',
    ) {}
}
