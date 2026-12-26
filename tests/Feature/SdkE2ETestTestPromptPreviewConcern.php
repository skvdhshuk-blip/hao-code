<?php

declare(strict_types=1);

namespace Tests\Feature;

use HaoCode\Sdk\HaoCode;
use HaoCode\Sdk\HaoCodeConfig;
use Symfony\Component\HttpClient\Response\MockResponse;
use Tests\Support\MockAnthropicSse;

trait SdkE2ETestTestPromptPreviewConcern
{
    public function test_preview_prompt_returns_system_and_tools_without_a_request(): void
    {
        $this->bootWithMock([]);
        chdir($this->projectDir);

        $preview = HaoCode::previewPrompt(new HaoCodeConfig(
            allowedTools: ['Read'],
            ephemeral: true,
        ));

        $this->assertArrayHasKey('system', $preview);
        $this->assertArrayHasKey('tools', $preview);
        $this->assertNotEmpty($preview['system']);
        $this->assertContains('Read', array_column($preview['tools'], 'name'));
    }

    public function test_query_result_carries_the_resolved_model_limits(): void
    {
        $this->bootWithMock([
            MockAnthropicSse::textResponse('metadata'),
        ], model: 'claude-sonnet-4-6');
        chdir($this->projectDir);

        $result = HaoCode::query('hello', new HaoCodeConfig(
            allowedTools: [],
            ephemeral: true,
        ));

        $this->assertSame('claude-sonnet-4-6', $result->model);
        $this->assertSame(200_000, $result->contextWindow);
        $this->assertSame(4_096, $result->maxOutputTokens);
    }

    public function test_query_honors_the_configured_context_window(): void
    {
        $this->bootWithMock([MockAnthropicSse::textResponse('ok')]);
        chdir($this->projectDir);

        $result = HaoCode::query('hello', new HaoCodeConfig(contextWindow: 131_072));

        $this->assertSame(131_072, $result->contextWindow);
    }

    public function test_preview_discovers_inline_mcp_tools_without_a_settings_file(): void
    {
        $this->bootWithMock([]);
        chdir($this->projectDir);

        $preview = HaoCode::previewPrompt(new HaoCodeConfig(
            allowedTools: ['mcp__demo__*'],
            mcpServers: ['demo' => [
                'transport' => 'stdio',
                'command' => PHP_BINARY,
                'args' => [dirname(__DIR__).'/fixtures/mcp-jsonl-probe-server.php'],
            ]],
        ));

        $this->assertSame(['mcp__demo__echo_value'], array_column($preview['tools'], 'name'));
    }
}
