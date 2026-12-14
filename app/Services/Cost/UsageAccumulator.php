<?php

declare(strict_types=1);

namespace HaoCode\Services\Cost;

/**
 * Shared mutable token counters for a root run and nested AgentAsTool children.
 *
 * @internal
 */
final class UsageAccumulator
{
    private int $inputTokens = 0;
    private int $outputTokens = 0;
    private int $cacheCreationTokens = 0;
    private int $cacheReadTokens = 0;
    private float $cost = 0.0;

    /** @var list<array<string, mixed>> */
    private array $modelCalls = [];

    /**
     * Normalize provider telemetry before it reaches usage totals or budget
     * accounting. Compatible gateways are external input: malformed usage
     * must never make totals/costs decrease or invalidate a shared ledger.
     *
     * @param array<string, mixed> $usage
     * @return array{input_tokens: int, context_input_tokens: int, output_tokens: int, cache_creation_input_tokens: int, cache_read_input_tokens: int}
     */
    public static function normalize(array $usage): array
    {
        $input = self::nonNegativeUsageCount($usage['input_tokens'] ?? null) ?? 0;
        $contextInput = self::nonNegativeUsageCount($usage['context_input_tokens'] ?? null) ?? $input;

        return [
            'input_tokens' => $input,
            'context_input_tokens' => $contextInput,
            'output_tokens' => self::nonNegativeUsageCount($usage['output_tokens'] ?? null) ?? 0,
            'cache_creation_input_tokens' => self::nonNegativeUsageCount(
                $usage['cache_creation_input_tokens'] ?? null,
            ) ?? 0,
            'cache_read_input_tokens' => self::nonNegativeUsageCount(
                $usage['cache_read_input_tokens'] ?? null,
            ) ?? 0,
        ];
    }

    private static function nonNegativeUsageCount(mixed $value): ?int
    {
        if (is_int($value)) {
            return $value >= 0 ? $value : null;
        }
        if (is_float($value)) {
            return is_finite($value) && $value >= 0 ? (int) $value : null;
        }
        if (is_string($value) && is_numeric($value)) {
            $number = (float) $value;

            return is_finite($number) && $number >= 0 ? (int) $number : null;
        }

        return null;
    }

    public function add(
        int $inputTokens,
        int $outputTokens,
        int $cacheCreationTokens = 0,
        int $cacheReadTokens = 0,
    ): void {
        $this->inputTokens += max(0, $inputTokens);
        $this->outputTokens += max(0, $outputTokens);
        $this->cacheCreationTokens += max(0, $cacheCreationTokens);
        $this->cacheReadTokens += max(0, $cacheReadTokens);
    }

    public function getInputTokens(): int
    {
        return $this->inputTokens;
    }

    public function getOutputTokens(): int
    {
        return $this->outputTokens;
    }

    public function getCacheCreationTokens(): int
    {
        return $this->cacheCreationTokens;
    }

    public function getCacheReadTokens(): int
    {
        return $this->cacheReadTokens;
    }

    public function addCost(float $cost): void
    {
        $this->cost += max(0.0, $cost);
    }

    public function ensureCostAtLeast(float $cost): void
    {
        $this->cost = max($this->cost, max(0.0, $cost));
    }

    public function getCost(): float
    {
        return $this->cost;
    }

    /** @param array<string, mixed> $call */
    public function addModelCall(array $call): void
    {
        $this->modelCalls[] = $call;
    }

    public function modelCallCount(): int
    {
        return count($this->modelCalls);
    }

    /** @return list<array<string, mixed>> */
    public function getModelCalls(): array
    {
        return $this->modelCalls;
    }

    /** @return list<array<string, mixed>> */
    public function modelCallsSince(int $offset): array
    {
        return array_slice($this->modelCalls, max(0, $offset));
    }

    public function reset(): void
    {
        $this->inputTokens = 0;
        $this->outputTokens = 0;
        $this->cacheCreationTokens = 0;
        $this->cacheReadTokens = 0;
        $this->cost = 0.0;
        $this->modelCalls = [];
    }
}
