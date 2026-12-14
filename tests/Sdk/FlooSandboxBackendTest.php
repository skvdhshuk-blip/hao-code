<?php

namespace Tests\Sdk;

use HaoCode\Sdk\Sandbox\Backends\FlooSandboxBackend;
use HaoCode\Sdk\Sandbox\Floo\FlooClient;
use HaoCode\Sdk\Sandbox\SandboxConfig;
use HaoCode\Sdk\Sandbox\SandboxManager;
use HaoCode\Sdk\Sandbox\SandboxRuntime;
use HaoCode\Sdk\Sandbox\SandboxSearchMetadata;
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
                return new MockResponse('{"id":"sbx-1","app_id":"app-uuid","app_name":"hao-code"}', ['http_code' => 201]);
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
            new MockResponse('', ['http_code' => 204]),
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
            new MockResponse(str_repeat('x', 4 * 1024 * 1024 + 1)),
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

        $overflow = $backend->exec('large');
        $this->assertSame(1, $overflow['exitCode']);
        $this->assertTrue($overflow['outputLimited']);
        $this->assertSame('', $overflow['stdout']);
    }

    public function test_binary_files_and_directory_listing_use_only_the_file_api(): void
    {
        $write = new MockResponse('', ['http_code' => 204]);
        $list = new MockResponse('{"files":[{"name":"z","type":"dir","size":0},{"name":"a + b","type":"file","size":2}]}');
        $http = new MockHttpClient([$write, new MockResponse('{"content":"AP8=","encoding":"base64"}'), $list]);
        $config = SandboxConfig::floo(sandboxId: 'sbx-1', apiKey: 'test');
        $backend = new FlooSandboxBackend($config, FlooClient::fromOptions($config->options, $http));
        $backend->writeFile('/work/a + b', "\0\xff");
        $this->assertSame('PUT', $write->getRequestMethod());
        $this->assertStringEndsWith('/files/content?path=%2Fwork%2Fa%20%2B%20b', $write->getRequestUrl());
        $this->assertJsonStringEqualsJsonString(
            '{"content":"AP8=","encoding":"base64"}',
            $write->getRequestOptions()['body'],
        );
        $this->assertSame("\0\xff", $backend->readFile('/work/a + b'));
        $this->assertSame(['/work/a + b', '/work/z'], $backend->list('/work'));
        $this->assertSame('GET', $list->getRequestMethod());
        $this->assertStringEndsWith('/files?path=%2Fwork', $list->getRequestUrl());
    }

    public function test_close_terminates_only_a_created_sandbox(): void
    {
        $methods = [];
        $http = new MockHttpClient(function (string $method, string $url) use (&$methods): MockResponse {
            $methods[] = $method.' '.$url;
            if (str_ends_with($url, '/v1/orgs/sandboxes')) {
                return new MockResponse('{"id":"sbx-new"}', ['http_code' => 201]);
            }

            return new MockResponse('', ['http_code' => 204]);
        });
        $config = SandboxConfig::floo(apiKey: 'floo_test');
        $backend = new FlooSandboxBackend($config, new FlooClient(apiKey: 'floo_test', httpClient: $http));
        $backend->writeFile('/workspace/a.txt', 'alpha');
        $backend->close();
        $backend->close();
        $this->assertSame([
            'POST https://api.getfloo.com/v1/orgs/sandboxes',
            'PUT https://api.getfloo.com/v1/orgs/sandboxes/sbx-new/files/content?path=%2Fworkspace%2Fa.txt',
            'POST https://api.getfloo.com/v1/orgs/sandboxes/sbx-new/terminate',
        ], $methods);

        $reattachedMethods = [];
        $reattachedHttp = new MockHttpClient(function (string $method, string $url) use (&$reattachedMethods): MockResponse {
            $reattachedMethods[] = $method;

            return new MockResponse('{}', ['http_code' => 200]);
        });
        $reattached = new FlooSandboxBackend(
            SandboxConfig::floo(sandboxId: 'sbx-1', apiKey: 'floo_test'),
            new FlooClient(apiKey: 'floo_test', sandboxId: 'sbx-1', httpClient: $reattachedHttp),
        );
        $this->assertSame('floo:sbx-1', $reattached->rootLabel());
        $reattached->close();
        $this->assertSame([], $reattachedMethods);
    }

    public function test_resume_uses_the_original_workspace_without_reuploading_or_trusting_saved_credentials(): void
    {
        $http = new MockHttpClient([new MockResponse('{"id":"sbx-created"}', ['http_code' => 201])]);
        $config = SandboxConfig::floo(apiKey: 'original-key', mode: 'full', sync: 'upload-cwd');
        $runtime = new SandboxRuntime($config, new FlooSandboxBackend($config, FlooClient::fromOptions($config->options, $http)));
        $lease = $runtime->exportLease();
        $runtime->detach();
        $runtime->close();
        $this->assertSame(1, $http->getRequestsCount());
        $this->assertStringNotContainsString('original-key', json_encode($lease, JSON_THROW_ON_ERROR));

        $lease['options']['apiKey'] = 'untrusted';
        $lease['options']['endpoint'] = 'https://untrusted.invalid';
        $caller = SandboxConfig::floo(apiKey: 'current-key', sync: 'upload-cwd');
        $resumed = SandboxRuntime::configFromLease($lease, $caller);
        $this->assertSame('none', $resumed->sync);
        $this->assertSame('filesystem', $resumed->mode);
        $this->assertSame('current-key', $resumed->options['apiKey']);
        $this->assertSame('sbx-created', $resumed->options['sandboxId']);
        $this->assertSame('floo:sbx-created', SandboxManager::create($resumed)->backend->rootLabel());
        $withoutCaller = SandboxRuntime::configFromLease($lease);
        $this->assertNull($withoutCaller->options['apiKey'] ?? null);
        $this->assertNull($withoutCaller->options['endpoint'] ?? null);

        $this->expectExceptionMessage('sandbox_id');
        SandboxRuntime::configFromLease(['provider' => 'floo'], $caller);
    }

    public function test_exec_keeps_polling_during_quiet_commands_and_can_abort(): void
    {
        $reply = static function (): \Generator {
            yield '';
            yield '{"exit_code":0,"stdout":"done","stderr":"","timed_out":false,"truncated":false}';
        };
        $http = new MockHttpClient([new MockResponse($reply()), new MockResponse($reply())]);
        $config = SandboxConfig::floo(sandboxId: 'sbx-1', apiKey: 'floo_test');
        $backend = new FlooSandboxBackend($config, FlooClient::fromOptions($config->options, $http));
        $result = $backend->exec('sleep 1', shouldAbort: static fn () => false);
        $this->assertSame('done', $result['stdout']);
        $polls = 0;
        $aborted = $backend->exec('sleep 1', shouldAbort: static function () use (&$polls) {
            return ++$polls >= 4;
        });
        $this->assertTrue($aborted['aborted']);
        $this->assertSame(130, $aborted['exitCode']);
        $this->assertSame(2, $http->getRequestsCount());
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

    public function test_read_only_tools_stay_in_the_process_that_owns_the_floo_sandbox(): void
    {
        $runtime = SandboxManager::create(SandboxConfig::floo(apiKey: 'test'));
        $names = [];
        foreach ($runtime->tools() as $tool) {
            $names[] = $tool->name();
            $this->assertFalse($tool->isConcurrencySafe([]), $tool->name().' must not fork a separate Floo client');
        }
        $this->assertSame(['Read', 'Write', 'Glob', 'Grep'], $names);
        $runtime->close();
    }

    public function test_resume_rejects_an_unenforceable_network_policy(): void
    {
        $this->expectExceptionMessage('network policy');
        SandboxRuntime::configFromLease([
            'provider' => 'floo',
            'identity' => ['sandbox_id' => 'sbx-1'],
            'options' => ['network' => 'allow-all'],
        ], SandboxConfig::floo());
    }

    public function test_search_preserves_paths_and_does_not_report_a_timeout_as_no_matches(): void
    {
        $reply = static fn (string $stdout, bool $timeout = false) => new MockResponse(json_encode([
            'exit_code' => $timeout ? -1 : 0, 'stdout' => $stdout, 'stderr' => '',
            'timed_out' => $timeout, 'truncated' => false,
        ], JSON_THROW_ON_ERROR));
        $http = new MockHttpClient([
            $reply("/work/a:b.php\0/work/a b.php\0"),
            $reply("/work/a:b.php\0"."3:v:1\n/work/a b.php\0"."2:v:2\n"),
            $reply('', true),
        ]);
        $config = SandboxConfig::floo(sandboxId: 'sbx-1', apiKey: 'test', remoteCwd: '/work');
        $backend = new FlooSandboxBackend($config, FlooClient::fromOptions($config->options, $http));
        $this->assertSame(['/work/a:b.php', '/work/a b.php'], $backend->glob('*.php'));
        $this->assertSame([['file' => '/work/a:b.php', 'line' => 3, 'text' => 'v:1']],
            $backend->grep('v:', glob: '*.php', limit: 1));
        $this->assertTrue(SandboxSearchMetadata::consume($backend)['resultLimited']);
        $this->expectExceptionMessage('timed out');
        $backend->grep('v:');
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
