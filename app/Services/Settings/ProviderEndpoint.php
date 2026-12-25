<?php

declare(strict_types=1);

namespace HaoCode\Services\Settings;

use HaoAi\Model\DeepSeek;

/** Protocol selection and credential selection differ for hosted Chat Completions. */
final class ProviderEndpoint
{
    public static function credentialBucket(string $type, string $url): string
    {
        return $type === ProviderType::OPENAI_CHAT && DeepSeek::isOfficial($url) ? 'deepseek' : $type;
    }

    public static function keyVariable(string $bucket): string
    {
        return match ($bucket) {
            'deepseek' => 'DEEPSEEK_API_KEY',
            'anthropic' => 'ANTHROPIC_API_KEY',
            'gemini' => 'GEMINI_API_KEY',
            default => 'OPENAI_API_KEY',
        };
    }
}
