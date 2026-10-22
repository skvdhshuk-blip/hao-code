<?php

namespace HaoCode\Services\Settings;

/** @internal */
final class ModelCatalog
{
    public const SONNET = 'claude-sonnet-4-6';

    public const OPUS = 'claude-opus-4-8';

    public const HAIKU = 'claude-haiku-4-5-20251001';

    public const SONNET_5 = 'claude-sonnet-5';

    public const OPUS_5 = 'claude-opus-5';

    public const FABLE_5 = 'claude-fable-5';

    /**
     * Standard Claude API pricing per million tokens.
     *
     * @see https://platform.claude.com/docs/en/about-claude/pricing
     *
     * @var array<string, array{input: float, output: float, cache_write: float, cache_read: float}>
     */
    private const PRICING = [
        self::FABLE_5 => [
            'input' => 10.0,
            'output' => 50.0,
            'cache_write' => 12.50,
            'cache_read' => 1.0,
        ],
        self::OPUS_5 => [
            'input' => 5.0,
            'output' => 25.0,
            'cache_write' => 6.25,
            'cache_read' => 0.50,
        ],
        self::OPUS => [
            'input' => 5.0,
            'output' => 25.0,
            'cache_write' => 6.25,
            'cache_read' => 0.50,
        ],
        self::SONNET => [
            'input' => 3.0,
            'output' => 15.0,
            'cache_write' => 3.75,
            'cache_read' => 0.30,
        ],
        self::HAIKU => [
            'input' => 1.0,
            'output' => 5.0,
            'cache_write' => 1.25,
            'cache_read' => 0.10,
        ],
    ];

    /**
     * Model facts used when the caller did not state a limit itself.
     *
     * `context` and `max_output` are tokens; `strict` means the provider can
     * constrain a tool's arguments to its schema. Facts are deliberately
     * conservative: a wrong maximum is worse than a smaller, safe one.
     *
     * @var array<string, array{context: int, max_output: int, images: bool, tools: bool, strict: bool}>
     */
    private const CAPABILITIES = [
        self::FABLE_5 => ['context' => 200_000, 'max_output' => 32_000, 'images' => true, 'tools' => true, 'strict' => false],
        self::OPUS_5 => ['context' => 200_000, 'max_output' => 32_000, 'images' => true, 'tools' => true, 'strict' => false],
        self::SONNET_5 => ['context' => 200_000, 'max_output' => 64_000, 'images' => true, 'tools' => true, 'strict' => false],
        self::OPUS => ['context' => 200_000, 'max_output' => 32_000, 'images' => true, 'tools' => true, 'strict' => false],
        self::SONNET => ['context' => 200_000, 'max_output' => 64_000, 'images' => true, 'tools' => true, 'strict' => false],
        self::HAIKU => ['context' => 200_000, 'max_output' => 32_000, 'images' => true, 'tools' => true, 'strict' => false],
        'gpt-4.1' => ['context' => 1_047_576, 'max_output' => 32_768, 'images' => true, 'tools' => true, 'strict' => true],
        'gpt-4.1-mini' => ['context' => 1_047_576, 'max_output' => 32_768, 'images' => true, 'tools' => true, 'strict' => true],
        'gpt-4o' => ['context' => 128_000, 'max_output' => 16_384, 'images' => true, 'tools' => true, 'strict' => true],
        'gpt-4o-mini' => ['context' => 128_000, 'max_output' => 16_384, 'images' => true, 'tools' => true, 'strict' => true],
        'o3' => ['context' => 200_000, 'max_output' => 100_000, 'images' => true, 'tools' => true, 'strict' => true],
        'o4-mini' => ['context' => 200_000, 'max_output' => 100_000, 'images' => true, 'tools' => true, 'strict' => true],
        'deepseek-chat' => ['context' => 128_000, 'max_output' => 8_192, 'images' => false, 'tools' => true, 'strict' => false],
        'deepseek-reasoner' => ['context' => 128_000, 'max_output' => 8_192, 'images' => false, 'tools' => true, 'strict' => false],
        'kimi-for-coding' => ['context' => 262_144, 'max_output' => 32_768, 'images' => false, 'tools' => true, 'strict' => false],
        'gemini-2.5-pro' => ['context' => 1_048_576, 'max_output' => 65_536, 'images' => true, 'tools' => true, 'strict' => false],
        'gemini-2.5-flash' => ['context' => 1_048_576, 'max_output' => 65_536, 'images' => true, 'tools' => true, 'strict' => false],
    ];

    /**
     * @return array<string, string>
     */
    public static function agentAliases(): array
    {
        return [
            'sonnet' => self::SONNET,
            'opus' => self::OPUS,
            'haiku' => self::HAIKU,
        ];
    }

    /**
     * @return list<string>
     */
    public static function availableModels(): array
    {
        return [
            'kimi-for-coding',
            self::FABLE_5,
            self::OPUS_5,
            self::SONNET_5,
            self::SONNET,
            self::OPUS,
            self::HAIKU,
        ];
    }

    public static function requiresAdaptiveThinking(string $model): bool
    {
        $normalized = strtolower(trim($model));

        foreach ([
            self::FABLE_5,
            self::OPUS_5,
            self::SONNET_5,
            self::OPUS,
            'claude-opus-4-7',
        ] as $modelId) {
            if ($normalized === $modelId || str_starts_with($normalized, $modelId.'-')) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return array{input: float, output: float, cache_write: float, cache_read: float}|null
     */
    public static function pricingFor(string $providerType, string $model): ?array
    {
        if ($providerType !== 'anthropic') {
            return null;
        }

        $normalized = strtolower(trim($model));
        if ($normalized === self::SONNET_5 || str_starts_with($normalized, self::SONNET_5.'-')) {
            if (time() < strtotime('2026-09-01T00:00:00Z')) {
                return [
                    'input' => 2.0,
                    'output' => 10.0,
                    'cache_write' => 2.50,
                    'cache_read' => 0.20,
                ];
            }

            return [
                'input' => 3.0,
                'output' => 15.0,
                'cache_write' => 3.75,
                'cache_read' => 0.30,
            ];
        }
        foreach (self::PRICING as $modelId => $pricing) {
            if ($normalized === $modelId || str_starts_with($normalized, $modelId.'-')) {
                return $pricing;
            }
        }

        return null;
    }

    /**
     * Facts for a model, matched by family when the exact id is unknown.
     */
    public static function capabilitiesFor(string $providerType, string $model): ?ModelCapabilities
    {
        $normalized = strtolower(trim($model));
        if ($normalized === '') {
            return null;
        }

        $keys = array_keys(self::CAPABILITIES);
        usort($keys, static fn (string $a, string $b): int => strlen($b) <=> strlen($a));
        foreach ($keys as $key) {
            if (! self::matchesModel($normalized, $key)) {
                continue;
            }
            $facts = self::CAPABILITIES[$key];

            return new ModelCapabilities(
                model: $normalized,
                contextWindow: $facts['context'],
                maxOutputTokens: $facts['max_output'],
                supportsImages: $facts['images'],
                supportsTools: $facts['tools'],
                supportsStrictTools: $facts['strict'],
            );
        }

        // Family fallbacks keep a new dated model id from losing the limits of
        // the family it belongs to.
        if (str_starts_with($normalized, 'claude-')) {
            return new ModelCapabilities(
                model: $normalized,
                contextWindow: 200_000,
                maxOutputTokens: 32_000,
                supportsImages: true,
                supportsTools: true,
                source: 'family',
            );
        }
        if (str_starts_with($normalized, 'gpt-')
            || str_starts_with($normalized, 'o3')
            || str_starts_with($normalized, 'o4')) {
            return new ModelCapabilities(
                model: $normalized,
                contextWindow: 128_000,
                maxOutputTokens: 16_384,
                supportsImages: true,
                supportsTools: true,
                source: 'family',
            );
        }
        if (str_starts_with($normalized, 'deepseek-')) {
            return new ModelCapabilities(
                model: $normalized,
                contextWindow: 128_000,
                maxOutputTokens: 8_192,
                supportsImages: false,
                supportsTools: true,
                source: 'family',
            );
        }
        if (str_starts_with($normalized, 'gemini-')) {
            return new ModelCapabilities(
                model: $normalized,
                contextWindow: 1_048_576,
                maxOutputTokens: 65_536,
                supportsImages: true,
                supportsTools: true,
                source: 'family',
            );
        }
        if (str_starts_with($normalized, 'kimi-')) {
            return new ModelCapabilities(
                model: $normalized,
                contextWindow: 262_144,
                maxOutputTokens: 32_768,
                supportsImages: false,
                supportsTools: true,
                source: 'family',
            );
        }

        return null;
    }

    private static function matchesModel(string $model, string $key): bool
    {
        return $model === $key
            || str_starts_with($model, $key.'-')
            || str_starts_with($model, $key.':')
            || str_starts_with($model, $key.'/');
    }
}
