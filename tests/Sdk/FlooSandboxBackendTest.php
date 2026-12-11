<?php

namespace Tests\Sdk;

use HaoCode\Sdk\Sandbox\Backends\FlooSandboxBackend;
use HaoCode\Sdk\Sandbox\Floo\FlooClient;
use HaoCode\Sdk\Sandbox\SandboxConfig;
use HaoCode\Sdk\Sandbox\SandboxManager;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

class FlooSandboxBackendTest extends TestCase
{
    public function test_client_creates_sandbox_and_sends_bearer_and_org_headers(): void
    {
        $requests = [];
        $http = new MockHttpClient(function (string $method, string $url, array $options) use (&$requests): MockResponse {
            $requests[] = compact('method', 'url', 'options');
            if (str_ends_with($url, '/v1/orgs/sandboxes')) {
                return new MockResponse('{"id":"sbx-1","app_id":"app-uuid","app_name":"hao-code"}', ['http_code' => 200]);
            }

            return new MockResponse('{"content":"hello","encoding":"utf-8"}', ['http_code' => 200]);
        });

        $client = new FlooClient(apiKey: 'floo_test', orgId: 'org-uuid', httpClient: $http);

        $this->assertSame('hello', $client->readFile('/workspace/a.txt'));
        $this->assertSame('POST', $requests[0]['method']);
        $this->assertSame('https://api.getfloo.com/v1/orgs/sandboxes', $requests[0]['url']);
        $create = json_decode((string) ($requests[0]['options']['body'] ?? ''), true);
        $this->assertSame('hao-code', $create['app'] ?? null);
        $this->assertTrue($create['block_network'] ?? false);
        $this->assertSame(
            'https://api.getfloo.com/v1/orgs/sandboxes/sbx-1/files/content?path=%2Fworkspace%2Fa.txt',
            $requests[1]['url'],
        );
        $headers = implode("\n", $requests[1]['options']['headers']);
        $this->assertStringContainsString('Authorization: Bearer floo_test', $headers);
        $this->assertStringContainsString('X-Floo-Org-Id: org-uuid', $headers);
        $this->assertTrue($client->ownsSandbox());
    }

    public function test_backend_maps_file_and_exec_operations(): void
    {
        $http = new MockHttpClient([
            new MockResponse('{}', ['http_code' => 200]),
            new MockResponse('{"content":"alpha","encoding":"utf-8"}', ['http_code' => 200]),
            new MockResponse(
                '{"exit_code":7,"stdout":"ok\n","stderr":"warn","timed_out":false,"truncated":false}',
                ['http_code' => 200],
            ),
        ]);
        $client = new FlooClient(apiKey: 'floo_test', sandboxId: 'sbx-1', httpClient: $http);
        $backend = new FlooSandboxBackend(
            SandboxConfig::floo(sandboxId: 'sbx-1', apiKey: 'floo_test'),
            $client,
        );

        $backend->writeFile('/workspace/a.txt', 'alpha');
        $this->assertSame('alpha', $backend->readFile('/workspace/a.txt'));
        $exec = $backend->exec('echo ok', '/workspace', 5000);

        $this->assertSame(7, $exec['exitCode']);
        $this->assertSame("ok\n", $exec['stdout']);
        $this->assertSame('warn', $exec['stderr']);
        $this->assertFalse($exec['outputLimited'] ?? true);
        $this->assertSame('floo:sbx-1', $backend->rootLabel());
    }

    public function test_backend_caps_large_exec_output_and_maps_timeout(): void
    {
        $http = new MockHttpClient([
            new MockResponse(json_encode([
                'exit_code' => 0,
                'stdout' => str_repeat('x', 150000),
                'stderr' => '',
                'timed_out' => false,
                'truncated' => false,
            ], JSON_THROW_ON_ERROR), ['http_code' => 200]),
            new MockResponse(
                '{"exit_code":-1,"stdout":"","stderr":"","timed_out":true,"truncated":false}',
                ['http_code' => 200],
            ),
        ]);
        $client = new FlooClient(apiKey: 'floo_test', sandboxId: 'sbx-1', httpClient: $http);
        $backend = new FlooSandboxBackend(SandboxConfig::floo(sandboxId: 'sbx-1'), $client);

        $exec = $backend->exec('yes', '/workspace', 5000);
        $this->assertSame(1, $exec['exitCode']);
        $this->assertTrue($exec['outputLimited'] ?? false);
        $this->assertLessThanOrEqual(101000, strlen($exec['stdout']));

        $timedOut = $backend->exec('sleep 60', '/workspace', 1000);
        $this->assertSame(124, $timedOut['exitCode']);
        $this->assertTrue($timedOut['timedOut']);
    }

    public function test_close_terminates_only_a_created_sandbox(): void
    {
        $methods = [];
        $http = new MockHttpClient(function (string $method, string $url) use (&$methods): MockResponse {
            $methods[] = $method.' '.$url;
            if ($method === 'POST') {
                return new MockResponse('{"id":"sbx-new"}', ['http_code' => 200]);
            }

            return new MockResponse('{}', ['http_code' => 200]);
        });
        $config = SandboxConfig::floo(apiKey: 'floo_test');
        $backend = new FlooSandboxBackend($config, new FlooClient(apiKey: 'floo_test', httpClient: $http));
        $backend->writeFile('/workspace/a.txt', 'alpha');
        $backend->close();
        $this->assertContains('DELETE https://api.getfloo.com/v1/orgs/sandboxes/sbx-new', $methods);

        $reattachedMethods = [];
        $reattachedHttp = new MockHttpClient(function (string $method, string $url) use (&$reattachedMethods): MockResponse {
            $reattachedMethods[] = $method;

            return new MockResponse('{}', ['http_code' => 200]);
        });
        $reattached = new FlooSandboxBackend(
            SandboxConfig::floo(sandboxId: 'sbx-1', apiKey: 'floo_test'),
            new FlooClient(apiKey: 'floo_test', sandboxId: 'sbx-1', httpClient: $reattachedHttp),
        );
        $reattached->close();
        $this->assertSame([], $reattachedMethods);
    }

    public function test_config_validation_and_manager_registration(): void
    {
        $this->assertTrue(SandboxManager::supportsProvider('floo'));
        $config = SandboxConfig::floo();
        $this->assertSame('floo', $config->provider);
        $this->assertSame('blocked', $config->options['network']);

        $this->expectException(\InvalidArgumentException::class);
        SandboxConfig::floo(size: 'huge');
    }

    public function test_client_bounds_error_response_body(): void
    {
        $http = new MockHttpClient([
            new MockResponse(str_repeat('x', 128 * 1024), ['http_code' => 502]),
        ]);
        $client = new FlooClient(apiKey: 'floo_test', sandboxId: 'sbx-1', httpClient: $http);

        try {
            $client->readFile('/workspace/a.txt');
            $this->fail('Expected Floo HTTP error.');
        } catch (\RuntimeException $exception) {
            $this->assertLessThanOrEqual(64 * 1024 + strlen('Floo HTTP 502: '), strlen($exception->getMessage()));
        }
    }
}
