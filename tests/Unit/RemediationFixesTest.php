<?php

declare(strict_types=1);

namespace Tests\Unit;

use HaoCode\Sdk\AgentRunContextFactory;
use HaoCode\Sdk\HaoCodeConfig;
use HaoCode\Sdk\Message;
use HaoCode\Services\Agent\AgentFinalResponseCoordinator;
use HaoCode\Services\Agent\AgentTranscriptLifecycle;
use HaoCode\Services\Agent\ContextBuilder;
use HaoCode\Services\Agent\MessageHistory;
use HaoCode\Services\Agent\QueryEngine;
use HaoCode\Services\Agent\StreamProcessor;
use HaoCode\Services\Compact\ContextCompactor;
use HaoCode\Services\Cost\CostTracker;
use HaoCode\Services\FileEdit\HunkSequencer;
use HaoCode\Services\FileEdit\PatchApplier;
use HaoCode\Services\FileEdit\PatchEnvelopeParser;
use HaoCode\Services\FileHistory\FileHistoryManager;
use HaoCode\Services\Security\SecretScanner;
use HaoCode\Services\Session\SessionManager;
use HaoCode\Services\Telemetry\PhoenixTracer;
use HaoCode\Services\ToolResult\ToolResultStorage;
use HaoCode\Support\Runtime\ProcessSupervisor;
use HaoCode\Tools\Bash\BashTool;
use HaoCode\Tools\FileEdit\ApplyPatchTool;
use HaoCode\Tools\FileEdit\FileEditTool;
use HaoCode\Tools\FileRead\FileReadTool;
use HaoCode\Tools\Glob\GlobTool;
use HaoCode\Tools\ToolResult;
use HaoCode\Tools\ToolUseContext;
use Mockery;
use Tests\TestCase;

class RemediationFixesTest extends TestCase
{
    private string $tmpDir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->tmpDir = sys_get_temp_dir().'/haocode_rem_'.bin2hex(random_bytes(4));
        mkdir($this->tmpDir, 0755, true);
    }

    protected function tearDown(): void
    {
        $this->removeDir($this->tmpDir);
        Mockery::close();
        parent::tearDown();
    }

    public function test_same_turn_multiple_edits_succeed_without_promoting_pending_reads(): void
    {
        $edited = $this->tmpDir.'/edited.txt';
        $unread = $this->tmpDir.'/unread.txt';
        file_put_contents($edited, "alpha\nbeta\ngamma\n");
        file_put_contents($unread, "secret\n");

        $context = new ToolUseContext(workingDirectory: $this->tmpDir, sessionId: 's1');
        $read = new FileReadTool;
        $edit = new FileEditTool;

        $this->assertFalse($read->call(['file_path' => $edited], $context)->isError);

        $context->beginReadReceiptBatch();
        $this->assertFalse($read->call(['file_path' => $unread], $context)->isError);

        $first = $edit->call(['file_path' => $edited, 'old_string' => 'alpha', 'new_string' => 'ALPHA'], $context);
        $this->assertFalse($first->isError, $first->output);

        $second = $edit->call(['file_path' => $edited, 'old_string' => 'gamma', 'new_string' => 'GAMMA'], $context);
        $this->assertFalse($second->isError, $second->output);

        // Pending read of the other file must remain gated until batch commit.
        $blocked = $edit->call(['file_path' => $unread, 'old_string' => 'secret', 'new_string' => 'open'], $context);
        $this->assertTrue($blocked->isError);
        $this->assertStringContainsString('Read tool first', $blocked->output);
    }

    public function test_partial_read_allows_covered_range_edit_and_blocks_uncovered_lines(): void
    {
        $file = $this->tmpDir.'/partial.txt';
        file_put_contents($file, "line1\nline2\nline3\nline4\nline5\n");

        $context = new ToolUseContext(workingDirectory: $this->tmpDir, sessionId: 's2');
        $read = new FileReadTool;
        $edit = new FileEditTool;

        $this->assertFalse($read->call(['file_path' => $file, 'offset' => 1, 'limit' => 2], $context)->isError);
        $this->assertFalse($context->wasFileRead($file));

        $ok = $edit->call(['file_path' => $file, 'old_string' => 'line2', 'new_string' => "line2a\nline2b"], $context);
        $this->assertFalse($ok->isError, $ok->output);
        $this->assertFalse($context->wasFileRead($file));

        // Second edit within the still-covered shifted range succeeds.
        $ok2 = $edit->call(['file_path' => $file, 'old_string' => 'line2b', 'new_string' => 'line2B'], $context);
        $this->assertFalse($ok2->isError, $ok2->output);

        // Uncovered line 5 (now line 6) stays blocked with actionable hint.
        $fail = $edit->call(['file_path' => $file, 'old_string' => 'line5', 'new_string' => 'LINE5'], $context);
        $this->assertTrue($fail->isError);
        $this->assertStringContainsString('omit offset and limit', $fail->output);

        // replace_all remains blocked until the full file is read.
        $failAll = $edit->call([
            'file_path' => $file,
            'old_string' => 'line1',
            'new_string' => 'LINE1',
            'replace_all' => true,
        ], $context);
        $this->assertTrue($failAll->isError);
        $this->assertStringContainsString('omit offset and limit', $failAll->output);
    }

    public function test_apply_patch_allows_outside_cwd_when_unsandboxed_but_applier_defaults_to_strict(): void
    {
        $work = $this->tmpDir.'/work';
        $sibling = $this->tmpDir.'/sibling';
        mkdir($work, 0755, true);
        mkdir($sibling, 0755, true);
        $target = $sibling.'/note.txt';
        file_put_contents($target, "hello\n");

        $context = new ToolUseContext(workingDirectory: $work, sessionId: 's3');
        $context->recordFileRead($target);

        $parser = new PatchEnvelopeParser;
        $applier = new PatchApplier(
            $parser,
            new HunkSequencer,
            new SecretScanner,
            new FileHistoryManager(null, $work.'/.history'),
        );
        $patch = implode("\n", [
            '*** Begin Patch',
            "*** Update File: {$target}",
            '*** Begin Hunk',
            '-hello',
            '+world',
            '*** End Hunk',
            '*** End Patch',
        ]);

        // Direct PatchApplier::apply defaults to enforcing workingDirectory boundary.
        try {
            $applier->apply($patch, $context);
            $this->fail('Expected traversal rejection by default.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('outside working directory', $e->getMessage());
        }

        // Unsandboxed ApplyPatchTool permits editing a read file outside cwd.
        $tool = new ApplyPatchTool($applier, $parser, PhoenixTracer::fromConfig(['enabled' => false]));
        $result = $tool->call(['patch' => $patch], $context);
        $this->assertFalse($result->isError, $result->output);
        $this->assertSame("world\n", file_get_contents($target));
    }

    public function test_glob_skips_nested_ignored_dirs_and_narrows_static_prefix(): void
    {
        mkdir($this->tmpDir.'/packages/web/node_modules/pkg', 0755, true);
        mkdir($this->tmpDir.'/rust/target/debug', 0755, true);
        mkdir($this->tmpDir.'/sub/deep', 0755, true);
        file_put_contents($this->tmpDir.'/packages/web/node_modules/pkg/a.ts', 'x');
        file_put_contents($this->tmpDir.'/rust/target/debug/b.ts', 'x');
        file_put_contents($this->tmpDir.'/sub/deep/keep.ts', 'x');

        $glob = new GlobTool;
        $context = new ToolUseContext(workingDirectory: $this->tmpDir, sessionId: 's4');

        $all = $glob->call(['pattern' => '**/*.ts'], $context);
        $this->assertFalse($all->isError);
        $this->assertStringContainsString('sub/deep/keep.ts', $all->output);
        $this->assertStringNotContainsString('node_modules', $all->output);
        $this->assertStringNotContainsString('target', $all->output);

        $narrow = $glob->call(['pattern' => 'sub/deep/*.ts'], $context);
        $this->assertFalse($narrow->isError);
        $this->assertStringContainsString('sub/deep/keep.ts', $narrow->output);
    }

    public function test_bash_echoes_cwd_change_and_does_not_mask_compound_exit_code_one(): void
    {
        if (PHP_OS_FAMILY === 'Windows') {
            $this->markTestSkipped('POSIX bash test.');
        }

        $child = $this->tmpDir.'/nested';
        mkdir($child, 0755, true);
        $context = new ToolUseContext(workingDirectory: $this->tmpDir, sessionId: 'bash-'.uniqid());
        $bash = new BashTool;

        $cd = $bash->call(['command' => 'cd nested'], $context);
        $this->assertFalse($cd->isError, $cd->output);
        $this->assertStringContainsString('[cwd: '.(realpath($child) ?: $child).']', $cd->output);

        $compound = $bash->call(['command' => 'grep -q "" /dev/null; false'], $context);
        $this->assertTrue($compound->isError);
    }

    public function test_process_supervisor_does_not_leak_fd3_to_detached_child(): void
    {
        if (PHP_OS_FAMILY === 'Windows') {
            $this->markTestSkipped('POSIX FD test.');
        }

        $probe = $this->tmpDir.'/fd3.php';
        $marker = $this->tmpDir.'/done.txt';
        file_put_contents($probe, <<<'PHP'
<?php
require __DIR__ . '/../../autoload_unused.php';
PHP);
        // Close PHP's dup(3) handle before spawning so only raw FD 3 remains open
        // in the parent; ProcessSupervisor must isolate FD 3 from the child.
        $script = sprintf(
            'require %s; '
            .'$f = fopen("php://fd/3", "w"); fwrite($f, "parent\n"); fflush($f); fclose($f); '
            .'$p = \\HaoCode\\Support\\Runtime\\ProcessSupervisor::open("sleep 2.0 </dev/null >/dev/null 2>&1 & if (echo leaked >&3) 2>/dev/null; then echo OPEN; else echo CLOSED; fi", %s, ["PATH" => getenv("PATH") ?: "/usr/bin:/bin"], [0 => ["file", "/dev/null", "r"], 1 => ["pipe", "w"], 2 => ["pipe", "w"]], false); '
            .'echo trim((string) stream_get_contents($p["pipes"][1])); fclose($p["pipes"][1]); fclose($p["pipes"][2]); '
            .'\\HaoCode\\Support\\Runtime\\ProcessSupervisor::wait($p["process"], $p["pid"], 2.0);',
            var_export(dirname(__DIR__, 2).'/vendor/autoload.php', true),
            var_export($this->tmpDir, true),
        );
        $proc = proc_open(
            [PHP_BINARY, '-r', $script],
            [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w'], 3 => ['pipe', 'w']],
            $pipes,
            $this->tmpDir,
        );
        $this->assertIsResource($proc);
        $fd3 = (string) fgets($pipes[3]);
        $start = microtime(true);
        $fd3 .= (string) stream_get_contents($pipes[3]);
        $elapsed = microtime(true) - $start;
        $stdout = (string) stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        fclose($pipes[3]);
        proc_close($proc);

        $this->assertSame('CLOSED', $stdout);
        $this->assertSame("parent\n", $fd3);
        $this->assertLessThan(1.0, $elapsed, 'FD 3 stayed open until detached child exited.');
        @unlink($probe);
        @unlink($marker);
    }

    public function test_tool_result_storage_and_compactor_handle_multimodal_tool_results(): void
    {
        $storage = new ToolResultStorage($this->tmpDir, 'sess-mm');
        $imgBlock = ToolResult::success('Image file: a.png', contentBlocks: [
            ['type' => 'text', 'text' => 'Image file: a.png'],
            ['type' => 'image', 'source' => ['type' => 'base64', 'media_type' => 'image/png', 'data' => 'AAAA']],
        ])->toApiFormat('toolu_1');

        $kept = $storage->enforceMessageBudget([$imgBlock]);
        $this->assertIsArray($kept[0]['content']);

        $history = new MessageHistory;
        $history->addUserMessage('look');
        $history->addToolResultMessage([$imgBlock]);

        $compactor = new ContextCompactor(Mockery::mock(QueryEngine::class));
        $compactor->emergencyCompact($history, 200);
        $after = $history->getMessages();
        $content = $after[1]['content'][0]['content'];
        $this->assertIsString($content);
        $this->assertStringContainsString('omitted during emergency context compaction', $content);
    }

    public function test_read_rejects_image_when_model_lacks_vision_and_rejects_bmp(): void
    {
        $png = $this->tmpDir.'/tiny.png';
        file_put_contents($png, base64_decode(
            'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAusB9Y9Z9ZkAAAAASUVORK5CYII=',
            true,
        ));
        $bmp = $this->tmpDir.'/tiny.bmp';
        file_put_contents($bmp, "BM\x00\x00\x00\x00");

        $config = new HaoCodeConfig(providerType: 'openai_chat', model: 'deepseek-chat', apiKey: 'test', cwd: $this->tmpDir);
        $runContext = AgentRunContextFactory::make($config);
        $context = new ToolUseContext(workingDirectory: $this->tmpDir, sessionId: 's-img', runContext: $runContext);

        $read = new FileReadTool;
        if (! $runContext->settings->supportsImages()) {
            $denied = $read->call(['file_path' => $png], $context);
            $this->assertTrue($denied->isError);
            $this->assertStringContainsString('does not support image', $denied->output);
        }

        $plainContext = new ToolUseContext(workingDirectory: $this->tmpDir, sessionId: 's-bmp');
        $unsupported = $read->call(['file_path' => $bmp], $plainContext);
        $this->assertTrue($unsupported->isError);
        $this->assertStringContainsString('Unsupported image format', $unsupported->output);
    }

    public function test_final_response_coordinator_skips_micro_compact_when_within_budget(): void
    {
        $history = new MessageHistory;
        $history->addUserMessage('go');
        $big = str_repeat('x', 1500);
        for ($i = 1; $i <= 8; $i++) {
            $history->addAssistantMessage(['role' => 'assistant', 'content' => [['type' => 'tool_use', 'id' => "t{$i}", 'name' => 'Read', 'input' => []]]]);
            $history->addToolResultMessage([['type' => 'tool_result', 'tool_use_id' => "t{$i}", 'content' => $big, 'is_error' => false]]);
        }

        $compactor = Mockery::mock(ContextCompactor::class);
        $compactor->shouldNotReceive('microCompact');
        $compactor->shouldNotReceive('compact');
        $compactor->shouldNotReceive('emergencyCompact');

        $processor = Mockery::mock(StreamProcessor::class);
        $processor->shouldReceive('usage')->andReturn(new \HaoAi\Usage(100, 10));
        $processor->shouldReceive('getModel')->andReturn('claude-sonnet-4-6');
        $processor->shouldReceive('toAssistantMessage')->andReturn(['role' => 'assistant', 'content' => [['type' => 'text', 'text' => 'done']]]);
        $processor->shouldReceive('getAccumulatedText')->andReturn('done');

        $queryEngine = Mockery::mock(QueryEngine::class);
        $queryEngine->shouldReceive('query')->once()->andReturn($processor);

        $contextBuilder = Mockery::mock(ContextBuilder::class);
        $contextBuilder->shouldReceive('getTelemetrySystemPrompt')->andReturn([]);

        $costTracker = new CostTracker;
        $sessions = new SessionManager(persistenceEnabled: false, sessionPath: $this->tmpDir.'/sessions');
        $orchestrator = Mockery::mock(\HaoCode\Services\Agent\ToolOrchestrator::class);
        $transcript = new AgentTranscriptLifecycle($sessions, $orchestrator);

        $outcome = (new AgentFinalResponseCoordinator)->finalize(
            [],
            null,
            null,
            null,
            50,
            200_000,
            50,
            $compactor,
            $history,
            $queryEngine,
            $contextBuilder,
            $costTracker,
            $transcript,
            null,
            $sessions,
            static fn (): bool => false,
            static function (int $input, array $messages): void {},
        );

        $this->assertSame('done', $outcome->text);
    }

    public function test_config_supports_context_window_mcp_servers_wildcard_and_message_tool_use_id(): void
    {
        $config = new HaoCodeConfig(
            allowedTools: ['Read', 'mcp__paseo__*'],
            contextWindow: 131_072,
            mcpServers: ['paseo' => ['transport' => 'http', 'url' => 'http://127.0.0.1:9999/mcp']],
        );
        $filter = $config->toolFilter();
        $this->assertNotNull($filter);
        $this->assertTrue($filter('Read'));
        $this->assertTrue($filter('mcp__paseo__list_agents'));
        $this->assertFalse($filter('mcp__other__foo'));
        $this->assertFalse($filter('Bash'));

        $runContext = AgentRunContextFactory::make($config);
        $this->assertSame(131_072, $runContext->settings->getContextWindow());

        $start = Message::toolStart('Read', ['file_path' => 'a'], 'toolu_abc');
        $end = Message::toolResult('Read', 'ok', false, 12, null, 'toolu_abc');
        $this->assertSame('toolu_abc', $start->toolUseId);
        $this->assertSame('toolu_abc', $end->toolUseId);

        $this->expectException(\InvalidArgumentException::class);
        new HaoCodeConfig(contextWindow: 0);
    }

    private function removeDir(string $dir): void
    {
        if (! is_dir($dir)) {
            return;
        }
        foreach (scandir($dir) ?: [] as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            $path = $dir.'/'.$item;
            is_dir($path) ? $this->removeDir($path) : @unlink($path);
        }
        @rmdir($dir);
    }
}
