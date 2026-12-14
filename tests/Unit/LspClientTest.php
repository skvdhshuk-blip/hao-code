<?php

namespace Tests\Unit;

use HaoCode\Services\Lsp\LspClient;
use HaoCode\Services\Lsp\LspServerProcess;
use HaoCode\Tools\Lsp\LspTool;
use HaoCode\Tools\ToolUseContext;
use PHPUnit\Framework\TestCase;

class LspClientTest extends TestCase
{
    // ─── detectLanguage ───────────────────────────────────────────────────

    public function test_ts_extension_detects_typescript(): void
    {
        $this->assertSame('typescript', LspClient::detectLanguage('/src/app.ts'));
    }

    public function test_tsx_extension_detects_typescript(): void
    {
        $this->assertSame('typescript', LspClient::detectLanguage('/src/Component.tsx'));
    }

    public function test_js_extension_detects_javascript(): void
    {
        $this->assertSame('javascript', LspClient::detectLanguage('/src/app.js'));
    }

    public function test_jsx_extension_detects_javascript(): void
    {
        $this->assertSame('javascript', LspClient::detectLanguage('/src/App.jsx'));
    }

    public function test_mjs_extension_detects_javascript(): void
    {
        $this->assertSame('javascript', LspClient::detectLanguage('/src/module.mjs'));
    }

    public function test_php_extension_detects_php(): void
    {
        $this->assertSame('php', LspClient::detectLanguage('/app/Controller.php'));
    }

    public function test_py_extension_detects_python(): void
    {
        $this->assertSame('python', LspClient::detectLanguage('/script.py'));
    }

    public function test_pyi_extension_detects_python(): void
    {
        $this->assertSame('python', LspClient::detectLanguage('/stubs.pyi'));
    }

    public function test_go_extension_detects_go(): void
    {
        $this->assertSame('go', LspClient::detectLanguage('/main.go'));
    }

    public function test_rs_extension_detects_rust(): void
    {
        $this->assertSame('rust', LspClient::detectLanguage('/src/lib.rs'));
    }

    public function test_java_extension_detects_java(): void
    {
        $this->assertSame('java', LspClient::detectLanguage('/Main.java'));
    }

    public function test_c_extension_detects_c(): void
    {
        $this->assertSame('c', LspClient::detectLanguage('/main.c'));
    }

    public function test_h_extension_detects_c(): void
    {
        $this->assertSame('c', LspClient::detectLanguage('/header.h'));
    }

    public function test_cpp_extension_detects_cpp(): void
    {
        $this->assertSame('cpp', LspClient::detectLanguage('/main.cpp'));
    }

    public function test_unknown_extension_returns_unknown(): void
    {
        $this->assertSame('unknown', LspClient::detectLanguage('/file.xyz'));
    }

    public function test_no_extension_returns_unknown(): void
    {
        $this->assertSame('unknown', LspClient::detectLanguage('/Makefile'));
    }

    public function test_tool_distinguishes_empty_results_from_rpc_errors_and_isolates_project_roots(): void
    {
        if (PHP_OS_FAMILY === 'Windows') {
            $this->markTestSkipped('The test server uses a POSIX executable script.');
        }
        $root = sys_get_temp_dir().'/haocode-lsp-'.bin2hex(random_bytes(6));
        mkdir($root.'/one', 0700, true);
        mkdir($root.'/two');
        $path = getenv('PATH');
        file_put_contents($root.'/phpactor', '#!'.PHP_BINARY."\n".<<<'PHP'
<?php
while ($header = fgets(STDIN)) {
    if (! preg_match('/^Content-Length: (\d+)/i', $header, $length)) {
        continue;
    }
    fgets(STDIN);
    $request = json_decode(fread(STDIN, (int) $length[1]), true);
    if (! isset($request['id'])) {
        continue;
    }
    $response = ['jsonrpc' => '2.0', 'id' => $request['id']] + match ($request['method']) {
        'initialize' => ['result' => ['capabilities' => []]],
        'workspace/symbol' => ['result' => [['name' => basename(getcwd()), 'kind' => 5]]],
        'textDocument/hover' => ['error' => ['code' => -32603, 'message' => 'index unavailable']],
        default => ['result' => null],
    };
    $body = json_encode($response);
    echo 'Content-Length: '.strlen($body)."\r\n\r\n".$body;
}
PHP);
        chmod($root.'/phpactor', 0700);
        putenv("PATH={$root}:{$path}");
        try {
            $call = static fn (string $project, string $operation) => (new LspTool())->call(
                ['operation' => $operation, 'filePath' => "{$root}/{$project}/Example.php"],
                new ToolUseContext("{$root}/{$project}", 'lsp-test'),
            );
            $empty = $call('one', 'goToDefinition');
            $this->assertFalse($empty->isError);
            $this->assertStringContainsString('No results', $empty->output);
            $failed = $call('one', 'hover');
            $this->assertTrue($failed->isError);
            $this->assertStringContainsString('-32603', $failed->output);
            $this->assertStringContainsString('index unavailable', $failed->output);
            $this->assertStringContainsString('Class one', $call('one', 'workspaceSymbol')->output);
            $this->assertStringContainsString('Class two', $call('two', 'workspaceSymbol')->output);
        } finally {
            LspClient::shutdownAll();
            putenv('PATH='.$path);
            unlink($root.'/phpactor');
            rmdir($root.'/one');
            rmdir($root.'/two');
            rmdir($root);
        }
    }

    public function test_lsp_command_discovery_does_not_shell_out_to_which(): void
    {
        $source = file_get_contents((new \ReflectionClass(LspClient::class))->getFileName());

        $this->assertIsString($source);
        $this->assertStringNotContainsString('shell_exec', $source);
        $this->assertStringNotContainsString('which ', $source);
    }

    public function test_lsp_server_starts_from_argv_not_shell_command_string(): void
    {
        $clientSource = file_get_contents((new \ReflectionClass(LspClient::class))->getFileName());
        $serverSource = file_get_contents((new \ReflectionClass(LspServerProcess::class))->getFileName());

        $this->assertIsString($clientSource);
        $this->assertIsString($serverSource);
        $this->assertStringContainsString('new LspServerProcess($command)', $clientSource);
        $this->assertStringContainsString('private readonly array $command', $serverSource);
        $this->assertStringNotContainsString('private readonly string $command', $serverSource);
    }

    public function test_lsp_server_process_uses_bounded_non_blocking_stdio(): void
    {
        $serverSource = file_get_contents((new \ReflectionClass(LspServerProcess::class))->getFileName());

        $this->assertIsString($serverSource);
        $this->assertStringContainsString('stream_select', $serverSource);
        $this->assertStringContainsString('MAX_BUFFER_BYTES', $serverSource);
        $this->assertStringContainsString('ProcessSupervisor::terminateTree', $serverSource);
        $this->assertStringNotContainsString('fgets(', $serverSource);
    }
}
