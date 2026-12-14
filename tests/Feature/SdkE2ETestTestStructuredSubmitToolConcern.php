<?php

declare(strict_types=1);

namespace Tests\Feature;

use HaoCode\Contracts\RunTerminationReason;
use HaoCode\Sdk\HaoCode;
use HaoCode\Sdk\HaoCodeConfig;
use HaoCode\Sdk\SdkTool;
use Symfony\Component\HttpClient\Response\MockResponse;
use Tests\Support\MockAnthropicSse;

trait SdkE2ETestTestStructuredSubmitToolConcern
{
    public function test_structured_answer_is_submitted_through_one_tool_call(): void
    {
        $requests = 0;
        $this->bootWithMock([
            function (array $payload) use (&$requests): MockResponse {
                $requests++;
                $tools = is_array($payload['tools'] ?? null) ? $payload['tools'] : [];
                $submit = null;
                foreach ($tools as $tool) {
                    if (($tool['name'] ?? null) === 'SubmitStructuredResult') {
                        $submit = $tool;
                    }
                }

                $this->assertNotNull($submit, 'structured runs must advertise the submit tool');
                $this->assertSame(
                    'object',
                    $submit['input_schema']['type'] ?? null,
                    'the submit tool schema must be object-rooted',
                );
                $this->assertArrayHasKey('status', $submit['input_schema']['properties'] ?? []);
                $prompt = (string) (MockAnthropicSse::lastUserText($payload) ?? '');
                $this->assertStringContainsString('SubmitStructuredResult', $prompt);

                return MockAnthropicSse::toolUseResponse('submit_status', 'SubmitStructuredResult', [
                    'status' => 'ok',
                ]);
            },
        ]);

        $result = HaoCode::structured('Report the status.', [
            'type' => 'object',
            'required' => ['status'],
            'properties' => ['status' => ['type' => 'string']],
        ], new HaoCodeConfig(allowedTools: [], ephemeral: true));

        $this->assertSame('ok', $result->status);
        $this->assertSame(1, $requests, 'a valid submit must end the run without a follow-up request');
        $this->assertSame(
            RunTerminationReason::StructuredResult,
            $result->queryResult?->terminationReason,
        );
    }

    public function test_structured_array_root_is_wrapped_and_unwrapped_around_the_submit_tool(): void
    {
        $this->bootWithMock([
            function (array $payload): MockResponse {
                $tools = is_array($payload['tools'] ?? null) ? $payload['tools'] : [];
                $submit = null;
                foreach ($tools as $tool) {
                    if (($tool['name'] ?? null) === 'SubmitStructuredResult') {
                        $submit = $tool;
                    }
                }

                $this->assertNotNull($submit);
                $this->assertSame('object', $submit['input_schema']['type'] ?? null);
                $this->assertSame('array', $submit['input_schema']['properties']['items']['type'] ?? null);

                return MockAnthropicSse::toolUseResponse('submit_labels', 'SubmitStructuredResult', [
                    'items' => ['alpha', 'beta'],
                ]);
            },
        ]);

        $result = HaoCode::structured('Return two labels.', [
            'type' => 'array',
            'items' => ['type' => 'string'],
        ], new HaoCodeConfig(allowedTools: [], ephemeral: true));

        $this->assertSame(['alpha', 'beta'], $result->toArray());
    }

    public function test_correction_and_calls_after_submission_cannot_repeat_a_side_effect(): void
    {
        $counter = new class extends SdkTool {
            public int $calls = 0;

            public function name(): string { return 'RecordPayment'; }
            public function description(): string { return 'Simulate one payment.'; }
            public function parameters(): array { return ['id' => ['type' => 'string', 'required' => true]]; }
            public function handle(array $input): string { return 'recorded '.++$this->calls; }
        };
        $payment = ['id' => 'invoice-123'];
        $this->bootWithMock([
            MockAnthropicSse::toolUseResponse('original', 'RecordPayment', $payment),
            MockAnthropicSse::textResponse('invalid JSON'),
            MockAnthropicSse::toolUseResponse('repeated', 'RecordPayment', $payment),
            MockAnthropicSse::multiToolUseResponse([
                ['id' => 'submit', 'name' => 'SubmitStructuredResult', 'input' => ['ok' => true]],
                ['id' => 'after', 'name' => 'RecordPayment', 'input' => $payment],
            ]),
            MockAnthropicSse::textResponse('{"ok":true}'),
        ]);

        $result = HaoCode::structured('Record and report the payment', ['type' => 'object'], new HaoCodeConfig(
            cwd: $this->projectDir, tools: [$counter], allowedTools: ['RecordPayment'],
            permissionMode: 'bypass_permissions',
        ));

        $this->assertTrue($result->ok);
        $this->assertSame(1, $counter->calls);
    }

    public function test_an_initial_mixed_submit_batch_and_a_write_after_invalid_submit_are_blocked(): void
    {
        $write = ['file_path' => 'blocked.txt', 'content' => 'wrong'];
        $this->bootWithMock([
            MockAnthropicSse::multiToolUseResponse([
                ['id' => 'submit', 'name' => 'SubmitStructuredResult', 'input' => ['ok' => true]],
                ['id' => 'after', 'name' => 'Write', 'input' => $write],
            ]),
            function (array $payload): MockResponse {
                $this->assertSame(['SubmitStructuredResult'], array_column($payload['tools'], 'name'));
                return MockAnthropicSse::toolUseResponse('again', 'Write', ['file_path' => 'blocked.txt', 'content' => 'x']);
            },
            MockAnthropicSse::textResponse('{"ok":true}'),
        ]);
        $result = HaoCode::structured('report', ['type' => 'object'], new HaoCodeConfig(
            cwd: $this->projectDir, allowedTools: ['Write'], permissionMode: 'bypass_permissions',
        ));
        $this->assertTrue($result->ok);
        $this->assertFileDoesNotExist($this->projectDir.'/blocked.txt');
    }

    public function test_structured_preserves_json_object_and_array_identity(): void
    {
        $this->bootWithMock([
            MockAnthropicSse::textResponse('{}'),
            MockAnthropicSse::textResponse('[]'),
            MockAnthropicSse::textResponse('{"0":"value"}'),
            MockAnthropicSse::multiToolUseResponse([
                ['id' => 'numeric', 'name' => 'SubmitStructuredResult', 'input' => (object) ['value']],
            ]),
            MockAnthropicSse::textResponse('{"items":{},"0":"value"}'),
            MockAnthropicSse::toolUseResponse('submit', 'SubmitStructuredResult', ['items' => (object) []]),
            MockAnthropicSse::textResponse('{"items":{}}'),
        ]);
        $config = new HaoCodeConfig(structuredMaxRetries: 0);
        $this->assertSame('{}', HaoCode::structured('object', ['type' => 'object'], $config)->toJson());
        $this->assertSame('[]', HaoCode::structured('array', ['type' => 'array'], $config)->toJson());
        $this->assertSame('{"0":"value"}', HaoCode::structured('key', ['type' => 'object'], $config)->toJson());
        $this->assertSame('{"0":"value"}', HaoCode::structured('tool key', ['type' => 'object'], $config)->toJson());
        $schema = ['type' => 'object', 'properties' => ['items' => ['type' => 'object']]];
        $this->assertSame('{"items":{},"0":"value"}', HaoCode::structured('text', $schema, $config)->toJson());
        $this->assertSame('{"items":{}}', HaoCode::structured('tool', $schema, $config)->toJson());

        $schema['properties']['items']['type'] = 'array';
        $this->expectException(\HaoCode\Sdk\StructuredResultValidationException::class);
        HaoCode::structured('bad', $schema, $config);
    }

    public function test_invalid_submit_gets_a_correctable_tool_error_and_retries(): void
    {
        $requests = 0;
        $this->bootWithMock([
            function () use (&$requests): MockResponse {
                $requests++;

                return MockAnthropicSse::toolUseResponse('submit_bad', 'SubmitStructuredResult', ['other' => 'missing']);
            },
            function (array $payload) use (&$requests): MockResponse {
                $requests++;
                $toolResult = (string) (MockAnthropicSse::lastToolResultText($payload) ?? '');
                $this->assertStringContainsString('status', $toolResult);

                return MockAnthropicSse::toolUseResponse('submit_good', 'SubmitStructuredResult', [
                    'status' => 'recovered',
                ]);
            },
        ]);

        $result = HaoCode::structured('Report the status.', [
            'type' => 'object',
            'required' => ['status'],
            'properties' => ['status' => ['type' => 'string']],
        ], new HaoCodeConfig(allowedTools: [], ephemeral: true, structuredMaxRetries: 2));

        $this->assertSame('recovered', $result->status);
        $this->assertSame(2, $requests);
    }
}
