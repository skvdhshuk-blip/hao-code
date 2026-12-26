<?php

declare(strict_types=1);

namespace HaoCode\Sdk\Internal;

use HaoCode\Sdk\Agent;
use HaoCode\Sdk\HaoCodeConfig;
use HaoCode\Sdk\RunOptions;
use HaoCode\Services\Agent\RunLimits;

/** The effective SDK input and its validated limits for one run. @internal */
final class RunSpec
{
    public readonly RunLimits $limits;

    private function __construct(public readonly HaoCodeConfig $config)
    {
        $this->limits = new RunLimits(
            maxTurns: $config->maxTurns,
            maxTokens: $config->maxTokens,
            maxBudgetUsd: $config->maxBudgetUsd,
            thinkingEnabled: $config->thinkingEnabled,
            thinkingBudget: $config->thinkingBudget,
        );
    }

    public static function fromAgent(Agent $agent, ?RunOptions $options = null): self
    {
        return new self(($options ?? new RunOptions)->toConfig($agent));
    }

    public static function fromConfig(HaoCodeConfig $config): self
    {
        return new self($config);
    }
}
