<?php

namespace HaoCode\Services\Cost;

use HaoCode\Services\Settings\ModelCatalog;

/**
 * Tracks spending per session with configurable thresholds and warnings.
 */
class CostTracker
{
    private float $totalCost = 0.0;
    private readonly UsageAccumulator $localUsage;
    private float $warnThreshold;
    private float $stopThreshold;
    private bool $warnedAtThreshold = false;

    /** @var callable|null */
    private $onWarning = null;

    public function __construct(
        ?float $warnThreshold = null,
        ?float $stopThreshold = null,
        private readonly ?BudgetLedger $budgetLedger = null,
        private readonly ?UsageAccumulator $usageAccumulator = null,
    ) {
        $this->localUsage = new UsageAccumulator;
        $sharedLimit = $budgetLedger?->getLimit();
        $this->warnThreshold = $warnThreshold
            ?? ($sharedLimit !== null ? $sharedLimit * 0.8 : self::threshold('HAOCODE_COST_WARN', 5.0));
        $this->stopThreshold = $stopThreshold ?? $sharedLimit ?? self::threshold('HAOCODE_COST_STOP', 50.0);
    }

    private static function threshold(string $name, float $default): float
    {
        $value = $_ENV[$name] ?? $_SERVER[$name] ?? getenv($name);

        return $value === false ? $default : (float) $value;
    }

    private string $currentModel = ModelCatalog::SONNET;

    private string $providerType = 'anthropic';

    public function setModel(string $model): void
    {
        $this->currentModel = $model;
    }

    public function setProviderType(string $providerType): void
    {
        $this->providerType = $providerType;
    }

    /**
     * Synchronize the complete pricing identity immediately before a provider
     * request. Budgeted runs fail closed when that identity has no trusted
     * price instead of silently recording zero cost.
     *
     * @internal
     */
    public function setProviderContext(string $providerType, string $model): void
    {
        if ($this->budgetLedger !== null && ModelCatalog::pricingFor($providerType, $model) === null) {
            throw new \RuntimeException(
                "Cost budget requires pricing for model \"{$model}\" "
                ."on provider type \"{$providerType}\". No trusted pricing is configured.",
            );
        }

        $this->providerType = $providerType;
        $this->currentModel = $model;
    }

    /** @internal */
    public function setResponseModel(string $model): void
    {
        // Provider responses may report a deployment alias rather than the
        // requested catalog model. A budgeted request was already validated
        // against its resolved request identity before I/O; keep that trusted
        // price when the response alias is unknown instead of dropping usage
        // accounting or failing only after the external spend occurred.
        if ($this->budgetLedger !== null
            && ModelCatalog::pricingFor($this->providerType, $model) === null) {
            return;
        }

        $this->currentModel = $model;
    }

    /**
     * Get pricing for the current model.
     *
     * @return array{input: float, output: float, cache_write: float, cache_read: float}|null
     */
    private function getPricing(): ?array
    {
        return ModelCatalog::pricingFor($this->providerType, $this->currentModel);
    }

    public function isPricingAvailable(): bool
    {
        return $this->getPricing() !== null;
    }

    public function localUsage(): UsageAccumulator
    {
        return $this->localUsage;
    }

    /** Record all responses, including compaction and the final no-tools answer. */
    public function recordResponse(array $usage, ?string $model): int
    {
        $usage = UsageAccumulator::normalize($usage);
        $input = $usage['context_input_tokens'];
        $output = $usage['output_tokens'];
        $write = $usage['cache_creation_input_tokens'];
        $read = $usage['cache_read_input_tokens'];
        $this->localUsage->add($input, $output, $write, $read);
        $this->usageAccumulator?->add($input, $output, $write, $read);
        if ($model !== null) {
            $this->setResponseModel($model);
        }
        $this->addUsage($usage['input_tokens'], $output, $write, $read);

        return $input;
    }

    /**
     * Add cost from a single API call.
     */
    public function addUsage(int $inputTokens, int $outputTokens, int $cacheWriteTokens = 0, int $cacheReadTokens = 0): void
    {
        $pricing = $this->getPricing();
        if ($pricing === null) {
            return;
        }

        $cost = (
            $inputTokens * $pricing['input'] +
            $outputTokens * $pricing['output'] +
            $cacheWriteTokens * $pricing['cache_write'] +
            $cacheReadTokens * $pricing['cache_read']
        ) / 1_000_000;

        $this->totalCost += $cost;
        $this->usageAccumulator?->addCost($cost);
        $globalCost = $this->budgetLedger?->add($cost)
            ?? $this->usageAccumulator?->getCost()
            ?? $this->totalCost;

        $this->notifyWarning($globalCost);
    }

    private function notifyWarning(float $globalCost): void
    {
        if (! $this->warnedAtThreshold && $globalCost >= $this->warnThreshold) {
            $this->warnedAtThreshold = true;
            if ($this->onWarning) {
                ($this->onWarning)($globalCost, $this->warnThreshold, 'warning');
            }
        }
    }

    /**
     * Set a flat cost (used when importing from AgentLoop's accumulated totals).
     */
    public function setTotalCost(float $cost): void
    {
        $this->totalCost = max(0.0, $cost);
        $this->usageAccumulator?->ensureCostAtLeast($this->totalCost);
        $globalCost = $this->budgetLedger?->ensureAtLeast($this->totalCost)
            ?? $this->usageAccumulator?->getCost()
            ?? $this->totalCost;
        $this->warnedAtThreshold = $globalCost >= $this->warnThreshold;
    }

    public function reset(): void
    {
        $this->localUsage->reset();
        $this->totalCost = 0.0;
        $this->warnedAtThreshold = false;
    }

    public function getTotalCost(): float
    {
        return $this->budgetLedger?->getSpent()
            ?? $this->usageAccumulator?->getCost()
            ?? $this->totalCost;
    }

    /** @internal */
    public function getLocalTotalCost(): float
    {
        return $this->totalCost;
    }

    /**
     * Check if the hard stop threshold has been exceeded.
     */
    public function shouldStop(): bool
    {
        // A child can cross the threshold before the parent sends another request.
        $budget = $this->budgetLedger?->status();
        $spent = $budget['spent'] ?? $this->getTotalCost();
        if ($spent > 0) {
            $this->notifyWarning($spent);
        }

        return $budget['exhausted'] ?? $spent >= $this->stopThreshold;
    }

    /**
     * Check if the warning threshold has been reached.
     */
    public function shouldWarn(): bool
    {
        return $this->getTotalCost() >= $this->warnThreshold;
    }

    public function setOnWarning(callable $callback): void
    {
        $this->onWarning = $callback;
    }

    /** Attach a stream listener for the lifetime of one SDK operation. */
    public function subscribeWarning(callable $listener): \Closure
    {
        $previous = $this->onWarning;
        $this->onWarning = static function (float $cost, float $threshold, string $type) use ($previous, $listener): void {
            if ($previous !== null) {
                $previous($cost, $threshold, $type);
            }
            $listener($cost, $threshold);
        };

        return function () use ($previous): void {
            $this->onWarning = $previous;
        };
    }

    public function getWarnThreshold(): float
    {
        return $this->warnThreshold;
    }

    public function getStopThreshold(): float
    {
        return $this->stopThreshold;
    }

    public function setThresholds(float $warn, float $stop): void
    {
        $this->warnThreshold = $warn;
        $this->stopThreshold = $stop;
        $this->warnedAtThreshold = false;
    }

    /**
     * Get a summary string for display.
     */
    public function getSummary(): string
    {
        if (! $this->isPricingAvailable()) {
            return "Cost unavailable for model {$this->currentModel} ({$this->providerType})";
        }

        $format = static fn (float $amount): string => '$'.number_format($amount, $amount < 0.01 ? 6 : 2);
        $cost = $format($this->getTotalCost());
        $warn = $format($this->warnThreshold);
        $stop = $format($this->stopThreshold);

        return "Cost: {$cost} (warn at {$warn}, stop at {$stop})";
    }
}
