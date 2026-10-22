<?php

declare(strict_types=1);

namespace Tests\Feature;

use HaoCode\Sdk\HaoCode;
use HaoCode\Sdk\HaoCodeConfig;
use Tests\Support\MockAnthropicSse;

trait SdkE2ETestTestModelCallLedgerConcern
{
    public function test_query_result_carries_one_ledger_record_per_model_call(): void
    {
        $this->bootWithMock([
            MockAnthropicSse::textResponse('first'),
            MockAnthropicSse::textResponse('second'),
        ]);
        chdir($this->projectDir);

        $conversation = HaoCode::conversation(new HaoCodeConfig(
            allowedTools: [],
            ephemeral: true,
        ));
        try {
            $first = $conversation->send('one');
            $second = $conversation->send('two');
        } finally {
            $conversation->close();
        }

        $this->assertCount(1, $first->calls, 'each operation reports only its own calls');
        $this->assertCount(1, $second->calls);

        $call = $first->calls[0];
        $this->assertSame('claude-test', $call['model']);
        $this->assertSame(32, $call['input_tokens']);
        $this->assertSame(200_000, $call['context_window']);
        $this->assertArrayHasKey('wait_ms', $call);
        $this->assertArrayHasKey('output_ms', $call);
        $this->assertArrayHasKey('total_ms', $call);
        $this->assertArrayHasKey('tool_calls', $call);
        $this->assertIsInt($call['wait_ms']);
        $this->assertIsInt($call['total_ms']);
    }
}
