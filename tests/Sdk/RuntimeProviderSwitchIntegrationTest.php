<?php

declare(strict_types=1);

namespace Tests\Sdk;

use HaoCode\Sdk\Credential;
use HaoCode\Sdk\CredentialPool;
use HaoCode\Sdk\HaoCodeConfig;
use HaoCode\Sdk\SdkRunFactory;
use HaoCode\Services\Agent\AgentLoopFactory;
use HaoCode\Services\Agent\ContextBudget;
use HaoCode\Services\Api\StreamingClient;
use HaoCode\Support\Runtime\SdkRuntime;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Tests\TestCase;

final class RuntimeProviderSwitchIntegrationTest extends TestCase
{
    private string $tempDirectory;

    protected function setUp(): void
    {
        parent::setUp();
        $this->tempDirectory = sys_get_temp_dir().'/haocode-provider-switch-'.bin2hex(random_bytes(4));
        mkdir($this->tempDirectory.'/.haocode', 0755, true);
    }

    protected function tearDown(): void
    {
        $this->removeDirectory($this->tempDirectory);
        parent::tearDown();
    }

    public function test_runtime_switch_uses_only_the_new_provider_identity_and_pool_bucket(): void
    {
        file_put_contents($this->tempDirectory.'/.haocode/settings.json', json_encode([
            'active_provider' => 'anthropic-main',
            'provider' => [
                'anthropic-main' => [
                    'type' => 'anthropic',
                    'api_key' => 'configured-anthropic-key',
                    'api_base_url' => 'https://api.anthropic.com',
                    'model' => 'claude-sonnet-4-6',
                ],
                'openai-main' => [
                    'type' => 'openai',
                    'api_key' => 'configured-openai-key',
                    'api_base_url' => 'https://api.openai.com',
                    'model' => 'gpt-5.2',
                    'max_tokens' => 4096,
                    'context_window' => 64000,
                ],
            ],
        ], JSON_THROW_ON_ERROR));
        $pool = new CredentialPool;
        $pool->add('anthropic', new Credential(apiKey: 'anthropic-pool-sentinel'));
        $pool->add('openai', new Credential(apiKey: 'openai-pool-key'));
        $request = [];
        $fixture = (string) file_get_contents(
            dirname(__DIR__).'/fixtures/provider-matrix/sse/openai-responses-text-only.sse',
        );
        $httpClient = new MockHttpClient(
            function (string $method, string $url, array $options) use (&$request, $fixture): MockResponse {
                $request = [
                    'method' => $method,
                    'url' => $url,
                    'headers' => $options['headers'] ?? [],
                    'body' => $options['body'] ?? '',
                ];

                return new MockResponse($fixture, ['http_code' => 200]);
            },
        );
        $client = new StreamingClient(
            apiKey: 'fallback-key',
            model: 'claude-sonnet-4-6',
            httpClient: $httpClient,
        );
        $run = SdkRunFactory::create(
            new HaoCodeConfig(
                cwd: $this->tempDirectory,
                credentialPool: $pool,
            ),
            SdkRuntime::app(AgentLoopFactory::class),
            $client,
        );

        try {
            $settings = $run->loop->getRunContext()?->settings;
            $this->assertNotNull($settings);
            $settings->set('active_provider', 'openai-main');

            $this->assertSame('hi', $run->loop->run('hello'));
            $this->assertSame('POST', $request['method']);
            $this->assertSame('https://api.openai.com/v1/responses', $request['url']);
            $this->assertSame('Bearer openai-pool-key', $this->headerValue($request['headers'], 'authorization'));
            $this->assertStringContainsString('"model":"gpt-5.2"', (string) $request['body']);

            $serializedRequest = json_encode($request, JSON_THROW_ON_ERROR);
            $this->assertStringNotContainsString('anthropic-pool-sentinel', $serializedRequest);
            $this->assertStringNotContainsString('configured-anthropic-key', $serializedRequest);
            $this->assertSame(
                ContextBudget::safeInputLimit(64000, 4096),
                $run->loop->getMaxEstimatedInputTokens(),
            );
        } finally {
            $run->close();
        }
    }

    public function test_runtime_switch_without_target_credentials_fails_before_http_without_old_key_fallback(): void
    {
        file_put_contents($this->tempDirectory.'/.haocode/settings.json', json_encode([
            'active_provider' => 'anthropic-main',
            'provider' => [
                'anthropic-main' => [
                    'type' => 'anthropic',
                    'api_key' => 'anthropic-secret-must-not-cross',
                    'api_base_url' => 'https://api.anthropic.com',
                    'model' => 'claude-sonnet-4-6',
                ],
                'openai-without-key' => [
                    'type' => 'openai',
                    'api_base_url' => 'https://api.openai.com',
                    'model' => 'gpt-5.2',
                ],
            ],
        ], JSON_THROW_ON_ERROR));
        $requestCount = 0;
        $httpClient = new MockHttpClient(
            function () use (&$requestCount): MockResponse {
                $requestCount++;

                return new MockResponse('', ['http_code' => 500]);
            },
        );
        $client = new StreamingClient(
            apiKey: 'anthropic-secret-must-not-cross',
            model: 'claude-sonnet-4-6',
            httpClient: $httpClient,
            providerType: 'anthropic',
        );
        $originalOpenAiKey = getenv('OPENAI_API_KEY');
        putenv('OPENAI_API_KEY');
        $run = null;

        try {
            $run = SdkRunFactory::create(
                new HaoCodeConfig(cwd: $this->tempDirectory),
                SdkRuntime::app(AgentLoopFactory::class),
                $client,
            );
            $settings = $run->loop->getRunContext()?->settings;
            $this->assertNotNull($settings);
            try {
                $settings->set('active_provider', 'openai-without-key');
                $this->fail('Expected the target provider switch to require its own API key.');
            } catch (\RuntimeException $exception) {
                $this->assertStringContainsString('provider type "openai"', $exception->getMessage());
                $this->assertStringNotContainsString('anthropic-secret-must-not-cross', $exception->getMessage());
            }

            $resolved = $settings->resolveProviderConfig();
            $this->assertSame('anthropic', $resolved->providerType);
            $this->assertSame('anthropic-secret-must-not-cross', $resolved->apiKey);
            $this->assertSame(0, $requestCount);
        } finally {
            $run?->close();
            $originalOpenAiKey === false
                ? putenv('OPENAI_API_KEY')
                : putenv('OPENAI_API_KEY='.$originalOpenAiKey);
        }
    }

    public function test_deepseek_preset_isolates_keys_even_when_the_active_gateway_uses_the_same_protocol(): void
    {
        file_put_contents($this->tempDirectory.'/.haocode/settings.json', json_encode([
            'active_provider' => 'gateway',
            'provider' => [
                'gateway' => [
                    'type' => 'openai_chat',
                    'api_key' => 'gateway-key',
                    'api_base_url' => 'https://gateway.example.com',
                    'model' => 'gateway-model',
                ],
            ],
        ], JSON_THROW_ON_ERROR));
        $pool = new CredentialPool;
        $pool->add('openai_chat', new Credential(apiKey: 'gateway-pool-key'));
        $config = new HaoCodeConfig(providerType: 'deepseek', cwd: $this->tempDirectory, credentialPool: $pool);
        $oldKey = getenv('DEEPSEEK_API_KEY');
        $oldOpenAiKey = getenv('OPENAI_API_KEY');
        putenv('DEEPSEEK_API_KEY=official-key');
        putenv('OPENAI_API_KEY=other-key');
        try {
            $resolved = SdkRunFactory::createValidatedRunContext($config)->settings->resolveProviderConfig();
            $this->assertSame('official-key', $resolved->apiKey);
            $this->assertSame('https://api.deepseek.com', $resolved->baseUrl);
            $this->assertSame('openai_chat', $resolved->providerType);
            $this->assertSame('deepseek-flash', $resolved->model);
            $this->assertSame(1_048_576, $resolved->contextWindow);
            $this->assertTrue($resolved->capabilities->supportsImages);

            putenv('DEEPSEEK_API_KEY');
            $this->expectException(\RuntimeException::class);
            $this->expectExceptionMessage('DEEPSEEK_API_KEY');
            SdkRunFactory::createValidatedRunContext($config);
        } finally {
            putenv($oldKey === false ? 'DEEPSEEK_API_KEY' : 'DEEPSEEK_API_KEY='.$oldKey);
            putenv($oldOpenAiKey === false ? 'OPENAI_API_KEY' : 'OPENAI_API_KEY='.$oldOpenAiKey);
        }
    }

    public function test_named_deepseek_provider_uses_its_own_pool_and_official_chat_endpoint(): void
    {
        file_put_contents($this->tempDirectory.'/.haocode/settings.json', json_encode([
            'active_provider' => 'official',
            'provider' => ['official' => ['type' => 'deepseek', 'model' => 'deepseek-v4-pro']],
        ], JSON_THROW_ON_ERROR));
        $pool = new CredentialPool;
        $pool->add('openai_chat', new Credential(apiKey: 'gateway-pool-key'));
        $pool->add('deepseek', new Credential(apiKey: 'official-pool-key'));
        $response = new MockResponse((string) file_get_contents(
            dirname(__DIR__).'/fixtures/provider-matrix/sse/openai-chat-text-only.sse',
        ));
        $run = SdkRunFactory::create(
            new HaoCodeConfig(cwd: $this->tempDirectory, credentialPool: $pool, thinkingEnabled: false),
            SdkRuntime::app(AgentLoopFactory::class),
            new StreamingClient(apiKey: '', model: 'other', httpClient: new MockHttpClient([$response])),
        );
        try {
            $this->assertSame('hi', $run->loop->run('hello'));
            $this->assertSame('https://api.deepseek.com/v1/chat/completions', $response->getRequestUrl());
            $options = $response->getRequestOptions();
            $this->assertSame('Bearer official-pool-key', $this->headerValue($options['headers'], 'authorization'));
            $body = json_decode($options['body'], true, 512, JSON_THROW_ON_ERROR);
            $this->assertSame('deepseek-v4-pro', $body['model']);
            $this->assertSame('disabled', $body['thinking']['type']);
        } finally {
            $run->close();
        }
    }

    public function test_deepseek_rejects_a_third_party_endpoint_before_io(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new HaoCodeConfig(providerType: 'deepseek', baseUrl: 'https://api.deepseek.com.example.org');
    }

    public function test_gemini_resolves_default_endpoint_isolated_env_key_and_pool_bucket(): void
    {
        $pool = new CredentialPool;
        $pool->add('anthropic', new Credential(apiKey: 'anthropic-pool-sentinel'));
        $pool->add('openai', new Credential(apiKey: 'openai-pool-sentinel'));
        $pool->add('gemini', new Credential(apiKey: 'gemini-pool-key'));
        $config = new HaoCodeConfig(
            providerType: 'gemini',
            model: 'gemini-2.5-flash',
            cwd: $this->tempDirectory,
            credentialPool: $pool,
        );
        $oldGemini = getenv('GEMINI_API_KEY');
        $oldAnthropic = getenv('ANTHROPIC_API_KEY');
        $oldOpenAi = getenv('OPENAI_API_KEY');
        putenv('GEMINI_API_KEY=gemini-env-key');
        putenv('ANTHROPIC_API_KEY=anthropic-env-sentinel');
        putenv('OPENAI_API_KEY=openai-env-sentinel');
        try {
            $resolved = SdkRunFactory::createValidatedRunContext($config)->settings->resolveProviderConfig();
            $this->assertSame('gemini', $resolved->providerType);
            $this->assertSame('gemini-env-key', $resolved->apiKey);
            $this->assertSame('https://generativelanguage.googleapis.com', $resolved->baseUrl);
            $this->assertSame('gemini-2.5-flash', $resolved->model);
            $this->assertSame(1_048_576, $resolved->contextWindow);

            $request = [];
            $fixture = (string) file_get_contents(
                dirname(__DIR__).'/fixtures/provider-matrix/sse/gemini-text-only.sse',
            );
            $client = new StreamingClient(
                apiKey: 'fallback-key',
                model: 'gemini-2.5-flash',
                httpClient: new MockHttpClient(function (string $method, string $url, array $options) use (&$request, $fixture): MockResponse {
                    $request = ['method' => $method, 'url' => $url, 'headers' => $options['headers'] ?? []];

                    return new MockResponse($fixture, ['http_code' => 200]);
                }),
                providerType: 'gemini',
            );
            $run = SdkRunFactory::create($config, SdkRuntime::app(AgentLoopFactory::class), $client);
            try {
                $this->assertSame('hi', $run->loop->run('hello'));
                $this->assertSame('POST', $request['method']);
                $this->assertSame(
                    'https://generativelanguage.googleapis.com/v1beta/models/gemini-2.5-flash:streamGenerateContent?alt=sse',
                    $request['url'],
                );
                $this->assertSame('gemini-pool-key', $this->headerValue($request['headers'], 'x-goog-api-key'));
                $this->assertNull($this->headerValue($request['headers'], 'authorization'));
                $this->assertNull($this->headerValue($request['headers'], 'x-api-key'));
            } finally {
                $run->close();
            }

            $noPoolConfig = new HaoCodeConfig(providerType: 'gemini', model: 'gemini-2.5-flash', cwd: $this->tempDirectory);
            putenv('GEMINI_API_KEY');
            $this->expectException(\RuntimeException::class);
            $this->expectExceptionMessage('GEMINI_API_KEY');
            SdkRunFactory::createValidatedRunContext($noPoolConfig);
        } finally {
            putenv($oldGemini === false ? 'GEMINI_API_KEY' : 'GEMINI_API_KEY='.$oldGemini);
            putenv($oldAnthropic === false ? 'ANTHROPIC_API_KEY' : 'ANTHROPIC_API_KEY='.$oldAnthropic);
            putenv($oldOpenAi === false ? 'OPENAI_API_KEY' : 'OPENAI_API_KEY='.$oldOpenAi);
        }
    }

    public function test_runtime_switch_from_anthropic_to_gemini_uses_only_gemini_credentials(): void
    {
        file_put_contents($this->tempDirectory.'/.haocode/settings.json', json_encode([
            'active_provider' => 'anthropic-main',
            'provider' => [
                'anthropic-main' => [
                    'type' => 'anthropic',
                    'api_key' => 'configured-anthropic-key',
                    'api_base_url' => 'https://api.anthropic.com',
                    'model' => 'claude-sonnet-4-6',
                ],
                'gemini-main' => [
                    'type' => 'gemini',
                    'api_key' => 'configured-gemini-key',
                    'model' => 'gemini-2.5-flash',
                ],
            ],
        ], JSON_THROW_ON_ERROR));
        $request = [];
        $fixture = (string) file_get_contents(
            dirname(__DIR__).'/fixtures/provider-matrix/sse/gemini-text-only.sse',
        );
        $client = new StreamingClient(
            apiKey: 'fallback-key',
            model: 'claude-sonnet-4-6',
            httpClient: new MockHttpClient(function (string $method, string $url, array $options) use (&$request, $fixture): MockResponse {
                $request = ['method' => $method, 'url' => $url, 'headers' => $options['headers'] ?? []];

                return new MockResponse($fixture, ['http_code' => 200]);
            }),
        );
        $run = SdkRunFactory::create(
            new HaoCodeConfig(cwd: $this->tempDirectory),
            SdkRuntime::app(AgentLoopFactory::class),
            $client,
        );
        try {
            $settings = $run->loop->getRunContext()?->settings;
            $this->assertNotNull($settings);
            $settings->set('active_provider', 'gemini-main');

            $this->assertSame('hi', $run->loop->run('hello'));
            $this->assertSame(
                'https://generativelanguage.googleapis.com/v1beta/models/gemini-2.5-flash:streamGenerateContent?alt=sse',
                $request['url'],
            );
            $this->assertSame('configured-gemini-key', $this->headerValue($request['headers'], 'x-goog-api-key'));
            $this->assertStringNotContainsString('configured-anthropic-key', json_encode($request, JSON_THROW_ON_ERROR));
        } finally {
            $run->close();
        }
    }

    /** @param list<string> $headers */
    private function headerValue(array $headers, string $name): ?string
    {
        foreach ($headers as $header) {
            if (stripos($header, $name.':') === 0) {
                return trim(substr($header, strlen($name) + 1));
            }
        }

        return null;
    }

    private function removeDirectory(string $directory): void
    {
        if (! is_dir($directory)) {
            return;
        }

        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($iterator as $item) {
            $item->isDir() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
        }
        @rmdir($directory);
    }
}
