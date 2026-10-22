<?php

declare(strict_types=1);

namespace Tests\Feature;

use HaoCode\Contracts\RunTerminationReason;
use HaoCode\Sdk\HaoCode;
use HaoCode\Sdk\HaoCodeConfig;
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

    public function test_invalid_submit_gets_a_correctable_tool_error_and_retries(): void
    {
        $requests = 0;
        $this->bootWithMock([
            function () use (&$requests): MockResponse {
                $requests++;

                return MockAnthropicSse::toolUseResponse('submit_bad', 'SubmitStructuredResult', []);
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
