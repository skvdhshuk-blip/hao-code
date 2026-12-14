<?php

namespace HaoCode\Services\Api;

use HaoAi\Provider\TextCompletion;
use HaoCode\Services\Settings\SettingsManager;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/** Session titles and away summaries are optional. A provider failure leaves them unset. */
class SimpleCompletionClient
{
    public function __construct(
        private readonly SettingsManager $settings,
        private readonly int $timeoutSeconds = 15,
        private readonly ?HttpClientInterface $httpClient = null,
    ) {}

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
