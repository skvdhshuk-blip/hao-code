<?php

namespace Tests\Unit;

use HaoCode\Tools\FileRead\FileReadTool;
use HaoCode\Tools\ToolUseContext;
use PHPUnit\Framework\TestCase;

class FileReadToolTest extends TestCase
{
    private FileReadTool $tool;
    private ToolUseContext $context;

    protected function setUp(): void
    {
        $this->tool = new FileReadTool;
        $this->context = new ToolUseContext(
            workingDirectory: sys_get_temp_dir(),
            sessionId: 'test-session',
        );
    }

    private function makeTmpFile(string $content): string
    {
        $path = tempnam(sys_get_temp_dir(), 'read_test_');
        file_put_contents($path, $content);
        return $path;
    }

    // ─── Basic reads ───────────────────────────────────────────────────────

    public function test_it_reads_a_text_file(): void
    {
        $file = $this->makeTmpFile("line one\nline two\nline three\n");

        $result = $this->tool->call(['file_path' => $file], $this->context);

        $this->assertFalse($result->isError);
        $this->assertStringContainsString('line one', $result->output);
        $this->assertStringContainsString('line two', $result->output);

        unlink($file);
    }

    public function test_it_includes_line_numbers_in_output(): void
    {
        $file = $this->makeTmpFile("alpha\nbeta\n");

        $result = $this->tool->call(['file_path' => $file], $this->context);

        $this->assertStringContainsString('1', $result->output);
        $this->assertStringContainsString('2', $result->output);

        unlink($file);
    }

    public function test_it_returns_error_for_nonexistent_file(): void
    {
        $result = $this->tool->call(['file_path' => '/tmp/no_such_file_haocode.txt'], $this->context);

        $this->assertTrue($result->isError);
        $this->assertStringContainsString('does not exist', $result->output);
    }

    public function test_it_returns_error_for_directory_path(): void
    {
        $result = $this->tool->call(['file_path' => sys_get_temp_dir()], $this->context);

        $this->assertTrue($result->isError);
        $this->assertStringContainsString('directory', $result->output);
    }

    // ─── offset and limit ─────────────────────────────────────────────────

    public function test_it_respects_line_offset(): void
    {
        $file = $this->makeTmpFile("line1\nline2\nline3\nline4\nline5\n");

        $result = $this->tool->call([
            'file_path' => $file,
            'offset' => 3,
        ], $this->context);

        $this->assertStringNotContainsString('line1', $result->output);
        $this->assertStringNotContainsString('line2', $result->output);
        $this->assertStringContainsString('line3', $result->output);

        unlink($file);
    }

    public function test_it_respects_line_limit(): void
    {
        $file = $this->makeTmpFile("line1\nline2\nline3\nline4\nline5\n");

        $result = $this->tool->call([
            'file_path' => $file,
            'limit' => 2,
        ], $this->context);

        $this->assertStringContainsString('line1', $result->output);
        $this->assertStringContainsString('line2', $result->output);
        $this->assertStringNotContainsString('line3', $result->output);

        unlink($file);
    }

    public function test_it_combines_offset_and_limit(): void
    {
        $file = $this->makeTmpFile("a\nb\nc\nd\ne\n");

        $result = $this->tool->call([
            'file_path' => $file,
            'offset' => 2,
            'limit' => 2,
        ], $this->context);

        $this->assertStringNotContainsString("\ta\n", $result->output);
        $this->assertStringContainsString('b', $result->output);
        $this->assertStringContainsString('c', $result->output);
        $this->assertStringNotContainsString("\td\n", $result->output);

        unlink($file);
    }

    // ─── isReadOnly ────────────────────────────────────────────────────────

    public function test_is_read_only_returns_true(): void
    {
        $this->assertTrue($this->tool->isReadOnly([]));
    }

    // ─── maxResultSizeChars ────────────────────────────────────────────────

    public function test_max_result_size_is_unlimited_to_prevent_truncation_loop(): void
    {
        $this->assertSame(PHP_INT_MAX, $this->tool->maxResultSizeChars());
    }

    // ─── Total line count appears in header ────────────────────────────────

    public function test_header_includes_total_line_count(): void
    {
        $file = $this->makeTmpFile("one\ntwo\nthree\n");

        $result = $this->tool->call(['file_path' => $file], $this->context);

        $this->assertStringContainsString('3 lines', $result->output);

        unlink($file);
    }

    public function test_it_returns_error_when_offset_exceeds_file_length(): void
    {
        // File has 3 lines; requesting offset 10 should return an error,
        // not a nonsensical "Lines 10-9" header with empty content.
        $file = $this->makeTmpFile("one\ntwo\nthree\n");

        $result = $this->tool->call(['file_path' => $file, 'offset' => 10], $this->context);

        $this->assertTrue($result->isError);
        $this->assertStringContainsString('Offset', $result->output);
        $this->assertStringContainsString('3', $result->output); // mentions actual line count

        unlink($file);
    }

    public function test_it_rejects_extremely_long_single_line_without_recording_receipt(): void
    {
        $file = $this->makeTmpFile(str_repeat('x', 1_000_001));

        $result = $this->tool->call(['file_path' => $file], $this->context);

        $this->assertTrue($result->isError);
        $this->assertStringContainsString('Line exceeds', $result->output);
        $this->assertFalse($this->context->wasFileRead($file));
        unlink($file);
    }

    public function test_large_text_window_is_rejected_before_building_an_unbounded_result(): void
    {
        $file = $this->makeTmpFile(str_repeat(str_repeat('x', 2_000)."\n", 600));

        $result = $this->tool->call(['file_path' => $file], $this->context);

        $this->assertTrue($result->isError);
        $this->assertStringContainsString('Read output exceeds', $result->output);
        $this->assertFalse($this->context->wasFileRead($file));
        unlink($file);
    }

    public function test_text_read_honors_abort_while_streaming_and_does_not_record_receipt(): void
    {
        $file = $this->makeTmpFile(str_repeat(str_repeat('x', 2_000)."\n", 2_000));
        $checks = 0;
        $context = new ToolUseContext(
            workingDirectory: sys_get_temp_dir(),
            sessionId: 'read-abort-session',
            shouldAbort: static function () use (&$checks): bool {
                $checks++;

                return $checks >= 2;
            },
        );

        $result = $this->tool->call(['file_path' => $file], $context);

        $this->assertTrue($result->isError);
        $this->assertSame('Tool execution aborted', $result->output);
        $this->assertFalse($context->wasFileRead($file));
        unlink($file);
    }

    public function test_failed_read_does_not_record_a_write_receipt(): void
    {
        $file = $this->makeTmpFile("one\ntwo\n");

        $result = $this->tool->call(['file_path' => $file, 'offset' => 10], $this->context);

        $this->assertTrue($result->isError);
        $this->assertFalse($this->context->wasFileRead($file));
        unlink($file);
    }

    public function test_partial_read_does_not_authorize_whole_file_mutation(): void
    {
        $file = $this->makeTmpFile("one\ntwo\nthree\n");

        $result = $this->tool->call(['file_path' => $file, 'limit' => 1], $this->context);

        $this->assertFalse($result->isError);
        $this->assertFalse($this->context->wasFileRead($file));
        $this->assertStringContainsString('partially read', $this->context->fileRevisionError($file) ?? '');
        unlink($file);
    }

    public function test_segmented_reads_authorize_after_all_lines_are_observed(): void
    {
        $file = $this->makeTmpFile("one\ntwo\nthree\nfour\n");

        $first = $this->tool->call(['file_path' => $file, 'offset' => 1, 'limit' => 2], $this->context);
        $this->assertFalse($first->isError);
        $this->assertFalse($this->context->wasFileRead($file));

        $second = $this->tool->call(['file_path' => $file, 'offset' => 3, 'limit' => 2], $this->context);
        $this->assertFalse($second->isError);

        $this->assertTrue($this->context->wasFileRead($file));
        $this->assertNull($this->context->fileRevisionError($file));
        unlink($file);
    }

    public function test_segmented_read_coverage_resets_when_file_changes(): void
    {
        $file = $this->makeTmpFile("one\ntwo\nthree\nfour\n");

        $first = $this->tool->call(['file_path' => $file, 'offset' => 1, 'limit' => 2], $this->context);
        $this->assertFalse($first->isError);

        file_put_contents($file, "one\ntwo\nchanged\nfour\n");

        $second = $this->tool->call(['file_path' => $file, 'offset' => 3, 'limit' => 2], $this->context);
        $this->assertFalse($second->isError);

        $this->assertFalse($this->context->wasFileRead($file));
        $this->assertStringContainsString('partially read', $this->context->fileRevisionError($file) ?? '');
        unlink($file);
    }

    public function test_segmented_read_coverage_promotes_only_after_pending_batch_commit(): void
    {
        $file = $this->makeTmpFile("one\ntwo\nthree\nfour\n");

        $first = $this->tool->call(['file_path' => $file, 'offset' => 1, 'limit' => 2], $this->context);
        $this->assertFalse($first->isError);

        $this->context->beginReadReceiptBatch();
        $second = $this->tool->call(['file_path' => $file, 'offset' => 3, 'limit' => 2], $this->context);
        $this->assertFalse($second->isError);
        $this->assertFalse($this->context->wasFileRead($file));

        $this->context->commitReadReceiptBatch();
        $this->assertTrue($this->context->wasFileRead($file));
        unlink($file);
    }

    public function test_image_returns_base64_content_block_without_raw_base64_in_text_output(): void
    {
        $pngBase64 = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAusB9Y9Z9ZkAAAAASUVORK5CYII=';
        $file = $this->makeTmpFile(base64_decode($pngBase64, true));

        $result = $this->tool->call(['file_path' => $file], $this->context);

        $this->assertFalse($result->isError, $result->output);
        $this->assertStringContainsString('image/png', $result->output);
        $this->assertStringNotContainsString($pngBase64, $result->output);
        $this->assertIsArray($result->contentBlocks);
        $this->assertCount(2, $result->contentBlocks);
        $this->assertSame('image', $result->contentBlocks[1]['type']);
        $this->assertSame('image/png', $result->contentBlocks[1]['source']['media_type']);
        $this->assertSame($pngBase64, $result->contentBlocks[1]['source']['data']);
        $this->assertFalse($this->context->wasFileRead($file));
        $api = $result->toApiFormat('toolu_img');
        $this->assertIsArray($api['content']);
        $this->assertSame('image', $api['content'][1]['type']);
        unlink($file);
    }

    public function test_extensionless_pdf_uses_pdf_boundary_and_records_no_receipt(): void
    {
        $file = $this->makeTmpFile("%PDF-1.4\nnot an extractable document\n");

        $result = $this->tool->call(['file_path' => $file], $this->context);

        $this->assertTrue($result->isError);
        $this->assertStringContainsString('PDF text could not be extracted', $result->output);
        $this->assertStringNotContainsString('%PDF-1.4', $result->output);
        $this->assertNull($this->context->getFileRevision($file));
        unlink($file);
    }

    public function test_validate_input_rejects_zero_pdf_page(): void
    {
        $error = $this->tool->validateInput(['file_path' => '/tmp/demo.pdf', 'pages' => '0'], $this->context);

        $this->assertNotNull($error);
        $this->assertStringContainsString('page 1', $error);
    }

    public function test_validate_input_rejects_reversed_pdf_page_range(): void
    {
        $error = $this->tool->validateInput(['file_path' => '/tmp/demo.pdf', 'pages' => '5-3'], $this->context);

        $this->assertNotNull($error);
        $this->assertStringContainsString('less than or equal', $error);
    }

    public function test_pdf_read_path_does_not_use_shell_exec(): void
    {
        $source = file_get_contents((new \ReflectionClass(FileReadTool::class))->getFileName());

        $this->assertIsString($source);
        $this->assertStringNotContainsString('shell_exec', $source);
        $this->assertStringNotContainsString('which pdftotext', $source);
    }

    public function test_pdf_extraction_honors_abort_and_kills_delayed_side_effects(): void
    {
        if (PHP_OS_FAMILY === 'Windows') {
            $this->markTestSkipped('POSIX shell script is used to simulate pdftotext abort behavior.');
        }

        $binDir = sys_get_temp_dir().'/haocode-pdftotext-bin-'.bin2hex(random_bytes(4));
        mkdir($binDir, 0700, true);
        $marker = $binDir.'/marker';
        $pdftotext = $binDir.'/pdftotext';
        file_put_contents($pdftotext, "#!/bin/sh\nsleep 1\nprintf leaked > ".escapeshellarg($marker)."\nprintf extracted\n");
        chmod($pdftotext, 0700);

        $file = $this->makeTmpFile("%PDF-1.4\nabort test\n");
        $oldPath = getenv('PATH');
        $start = microtime(true);
        $context = new ToolUseContext(
            workingDirectory: sys_get_temp_dir(),
            sessionId: 'pdf-abort-session',
            shouldAbort: static fn (): bool => microtime(true) >= $start + 0.05,
        );

        try {
            putenv('PATH='.$binDir.PATH_SEPARATOR.(is_string($oldPath) ? $oldPath : ''));

            $result = $this->tool->call(['file_path' => $file], $context);

            $this->assertTrue($result->isError);
            $this->assertTrue($result->metadata['aborted'] ?? false);
            $this->assertSame(130, $result->metadata['exitCode'] ?? null);
            $this->assertStringContainsString('interrupted', $result->output);

            usleep(1_100_000);
            $this->assertFileDoesNotExist($marker, 'Aborted PDF extraction must terminate delayed subprocess side effects');
        } finally {
            if (is_string($oldPath)) {
                putenv('PATH='.$oldPath);
            } else {
                putenv('PATH');
            }
            @unlink($file);
            @unlink($pdftotext);
            @unlink($marker);
            @rmdir($binDir);
        }
    }

    public function test_large_notebook_rendering_is_truncated_and_records_partial_receipt(): void
    {
        $notebook = [
            'cells' => [[
                'cell_type' => 'code',
                'source' => ['print("hello")'],
                'outputs' => [[
                    'output_type' => 'stream',
                    'text' => [str_repeat('x', 150_000)],
                ]],
            ]],
        ];
        $file = $this->makeTmpFile(json_encode($notebook));
        $notebookPath = $file.'.ipynb';
        rename($file, $notebookPath);

        $result = $this->tool->call(['file_path' => $notebookPath], $this->context);

        $this->assertFalse($result->isError, $result->output);
        $this->assertTrue($result->metadata['outputLimited'] ?? false);
        $this->assertStringContainsString('Notebook output truncated', $result->output);
        $this->assertFalse($this->context->wasFileRead($notebookPath));
        @unlink($notebookPath);
    }

    public function test_notebook_input_is_bounded_even_when_it_exceeds_the_cap(): void
    {
        $notebook = [
            'cells' => [],
            'metadata' => ['padding' => str_repeat('x', 8_388_608)],
        ];
        $file = $this->makeTmpFile(json_encode($notebook));
        $notebookPath = $file.'.ipynb';
        rename($file, $notebookPath);

        try {
            $result = $this->tool->call(['file_path' => $notebookPath], $this->context);

            $this->assertTrue($result->isError);
            $this->assertStringContainsString('Notebook too large', $result->output);
            $this->assertFalse($this->context->wasFileRead($notebookPath));
        } finally {
            @unlink($notebookPath);
        }
    }

    public function test_notebook_read_honors_abort_before_rendering(): void
    {
        $file = $this->makeTmpFile(json_encode([
            'cells' => [[
                'cell_type' => 'markdown',
                'source' => ['body'],
            ]],
        ]));
        $notebookPath = $file.'.ipynb';
        rename($file, $notebookPath);
        $context = new ToolUseContext(
            workingDirectory: sys_get_temp_dir(),
            sessionId: 'notebook-abort-session',
            shouldAbort: static fn (): bool => true,
        );

        $result = $this->tool->call(['file_path' => $notebookPath], $context);

        $this->assertSame('Tool execution aborted', $result->output);
        $this->assertFalse($context->wasFileRead($notebookPath));
        @unlink($notebookPath);
    }

    public function test_validate_input_rejects_bare_line_reference_without_path(): void
    {
        $error = $this->tool->validateInput(['file_path' => ':0'], $this->context);

        $this->assertNotNull($error);
        $this->assertStringContainsString('actual path', $error);
    }

    public function test_validate_input_bounds_line_window_requests(): void
    {
        $this->assertStringContainsString(
            'offset',
            (string) $this->tool->validateInput(['file_path' => '/tmp/demo.txt', 'offset' => 1_000_001], $this->context),
        );
        $this->assertStringContainsString(
            'limit',
            (string) $this->tool->validateInput(['file_path' => '/tmp/demo.txt', 'limit' => 10_001], $this->context),
        );
    }

    public function test_backfill_observable_input_strips_line_suffix_from_file_reference(): void
    {
        $file = $this->makeTmpFile("alpha\nbeta\n");

        $input = $this->tool->backfillObservableInput(['file_path' => $file . ':12'], $this->context);

        $this->assertSame($file, $input['file_path']);

        unlink($file);
    }
}
