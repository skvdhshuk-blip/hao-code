<?php

namespace HaoCode\Services\Settings;

/**
 * Resolves the effective model limits from the authorities, in order:
 * explicit caller configuration, a non-default configured default, the model
 * catalog, then the packaged fallback.
 *
 * @internal
 */
final class ModelLimitResolver
{
    public const DEFAULT_MAX_TOKENS = 16_384;

    public const DEFAULT_CONTEXT_WINDOW = 200_000;

    /**
     * @return array{max_tokens: int, context_window: int, capabilities: ModelCapabilities|null}
     */
    public static function resolve(
        string $providerType,
        string $model,
        ?int $explicitMaxTokens,
        mixed $configuredMaxTokens,
        ?int $explicitContextWindow,
        mixed $configuredContextWindow,
    ): array {
        $capabilities = ModelCatalog::capabilitiesFor($providerType, $model);

        $maxTokens = $explicitMaxTokens !== null && $explicitMaxTokens > 0
            ? $explicitMaxTokens
            : (is_numeric($configuredMaxTokens)
                && (int) $configuredMaxTokens > 0
                && (int) $configuredMaxTokens !== self::DEFAULT_MAX_TOKENS
                ? (int) $configuredMaxTokens
                : ($capabilities?->maxOutputTokens ?? self::DEFAULT_MAX_TOKENS));

        $contextWindow = $explicitContextWindow !== null && $explicitContextWindow > 0
            ? $explicitContextWindow
            : (is_numeric($configuredContextWindow)
                && (int) $configuredContextWindow > 0
                && (int) $configuredContextWindow !== self::DEFAULT_CONTEXT_WINDOW
                ? (int) $configuredContextWindow
                : ($capabilities?->contextWindow ?? self::DEFAULT_CONTEXT_WINDOW));

        return [
            'max_tokens' => $maxTokens,
            'context_window' => $contextWindow,
            'capabilities' => $capabilities,
        ];
    }
}
