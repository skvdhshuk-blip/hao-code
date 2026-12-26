<?php

namespace HaoCode\Services\Api;

use HaoAi\Model\ProviderType;
use HaoAi\Provider\TextCompletion;
use HaoCode\Services\Settings\SettingsManager;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/** Optional titles and summaries return null when the provider fails. */
class SimpleCompletionClient
{
    public function __construct(
        private readonly SettingsManager $settings,
        private readonly int $timeoutSeconds = 15,
        private readonly ?HttpClientInterface $httpClient = null,
    ) {}

    /** Keep both memory tiers on the same explicitly selected provider. */
    public static function forMemory(SettingsManager $settings, ?HttpClientInterface $httpClient): ?self
    {
        try {
            $settings = clone $settings;
            $supported = [ProviderType::ANTHROPIC, ProviderType::OPENAI_CHAT, ProviderType::GEMINI];
            if (! in_array($settings->getProviderType(), $supported, true) || $settings->getApiKey() === '') {
                return null;
            }

            return new self($settings, httpClient: new MemorySummaryHttpClient($httpClient));
        } catch (\Throwable) {
            return null;
        }
    }

    public function complete(
        string $systemPrompt,
        string $userPrompt,
        int $maxOutputTokens,
        string $modelOverride = '',
    ): ?string {
        try {
            return (new TextCompletion($this->httpClient, $this->timeoutSeconds))->complete(
                $this->settings->getProviderType(),
                $this->settings,
                $systemPrompt,
                $userPrompt,
                $maxOutputTokens,
                $modelOverride,
            );
        } catch (\Throwable) {
            return null;
        }
    }
}
