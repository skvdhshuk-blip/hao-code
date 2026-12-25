<?php

declare(strict_types=1);

namespace Tests\Provider;

use HaoCode\Services\Api\GeminiProvider;
use HaoCode\Services\Api\LlmProvider;
use Symfony\Component\HttpClient\MockHttpClient;

class GeminiMatrixTest extends ProviderMatrixContract
{
    protected function providerName(): string
    {
        return 'gemini';
    }

    protected function createMockProvider(string $sseFixturePath): LlmProvider
    {
        return new GeminiProvider(
            apiKey: 'test-key',
            model: 'gemini-2.5-flash',
            httpClient: self::buildMockClient($sseFixturePath),
        );
    }

    protected function createMockProviderMulti(MockHttpClient $client): LlmProvider
    {
        return new GeminiProvider(
            apiKey: 'test-key',
            model: 'gemini-2.5-flash',
            httpClient: $client,
        );
    }
}
