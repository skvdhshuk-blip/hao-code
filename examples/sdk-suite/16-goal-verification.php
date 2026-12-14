<?php

declare(strict_types=1);

use HaoCode\Sdk\HaoCode;
use HaoCode\Sdk\HaoCodeConfig;
use HaoCode\Services\Api\StreamingClient;
use HaoCode\Support\Runtime\SdkRuntime;
use Tests\Support\MockAnthropicSse;

require __DIR__.'/_bootstrap.php';

// Offline demo. Two fixed replies replace the HTTP connection.
$requests = [];
$model = 'claude-sonnet-4-6';
// Keep connection options out of HaoCodeConfig so the SDK uses this test client.
SdkRuntime::config([
    'haocode.api_key' => 'demo-only',
    'haocode.api_base_url' => 'http://127.0.0.1:1',
    'haocode.model' => $model,
    'haocode.active_provider' => null,
    'haocode.global_settings_path' => __DIR__.'/unused-settings.json',
]);
SdkRuntime::app()->instance(StreamingClient::class, new StreamingClient(
    apiKey: 'demo-only', model: $model, baseUrl: 'http://127.0.0.1:1',
    httpClient: MockAnthropicSse::client([
        MockAnthropicSse::textResponse('1200', model: $model),
        MockAnthropicSse::textResponse('1250', model: $model),
    ], $requests),
));

// A real application could fetch these amounts from MySQL. Keep the check read-only.
$invoiceCents = [500, 750];
$result = HaoCode::query('Add 500 and 750. Return the total in cents as digits.', new HaoCodeConfig(
    cwd: __DIR__, allowedTools: [],
    goal: 'Match the invoice total in cents.',
    goalVerificationRounds: 1,
    goalVerifier: static fn (string $goal, string $answer): bool|string =>
        trim($answer) === (string) array_sum($invoiceCents) ? true : 'Check both invoice lines again.',
));

printf("Total: %s cents | %s | %d checks | %d requests\n",
    $result->text, $result->usage['goal_status'], $result->usage['goal_checks'], count($requests),
);
exit($result->usage['goal_status'] === 'verified' ? 0 : 1);
