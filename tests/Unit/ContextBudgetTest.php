<?php

namespace Tests\Unit;

use HaoCode\Services\Agent\ContextBudget;
use PHPUnit\Framework\TestCase;

class ContextBudgetTest extends TestCase
{
    public function test_safe_input_limit_reserves_output_and_safety_margin(): void
    {
        $this->assertSame(113600, ContextBudget::safeInputLimit(128000, 8000));
        $this->assertSame(174000, ContextBudget::safeInputLimit(200000, 16000));
        $this->assertSame(566000, ContextBudget::safeInputLimit(1_000_000, 384_000));
    }

    public function test_safe_input_limit_never_becomes_zero_or_negative(): void
    {
        $this->assertSame(190000, ContextBudget::safeInputLimit(200000, 0));
        $this->assertSame(1, ContextBudget::safeInputLimit(200000, 300000));
    }

    public function test_estimate_counts_multibyte_text_and_image_blocks_separately(): void
    {
        $estimate = fn ($content) => ContextBudget::estimateTokens([], [['role' => 'user', 'content' => $content]], []);
        $this->assertGreaterThanOrEqual(1000, $estimate(str_repeat('中', 1000)));
        $this->assertLessThan(300, $estimate(str_repeat('a', 1000)));

        $image = ['type' => 'image', 'source' => ['type' => 'base64', 'data' => str_repeat('A', 80000)]];
        $this->assertLessThan(5000, $estimate([$image]));
        $this->assertGreaterThan($estimate([$image]), $estimate([$image, $image]));
        $this->assertGreaterThan(19000, $estimate(str_repeat('A', 80000)));
    }

    public function test_unencodable_model_input_reports_a_json_error_instead_of_a_token_count(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Cannot encode model input as JSON');

        ContextBudget::estimateTokens([], [], [['minimum' => INF]]);
    }

    public function test_fragment_truncation_has_one_shared_observable_marker(): void
    {
        $this->assertSame('short', ContextBudget::truncateFragment('short', 5));
        $this->assertSame(
            "long\n[... context truncated by Hao Code budget ...]",
            ContextBudget::truncateFragment('longer', 4),
        );
    }
}
