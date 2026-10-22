<?php

namespace HaoCode\Sdk;

use HaoCode\Contracts\RunTerminationReason;

/**
 * Result of an SDK query — carries the response text plus usage metadata.
 *
 * Implements Stringable so it works as a drop-in replacement for string:
 *   echo HaoCode::query('...');  // still works
 *   $result->cost;               // but also carries metadata
 *
 * @api
 */
class QueryResult implements \Stringable
{
    /** @api */
    public function __construct(
        /** @api */
        public readonly string $text,
        /** @api */
        public readonly array $usage,
        /** @api */
        public readonly float $cost,
        /** @api */
        public readonly ?string $sessionId = null,
        /**
         * Agent loop turns consumed by this operation (not cumulative conversation sends).
         *
         * @api
         */
        public readonly int $turnsUsed = 0,
        /** @api */
        public readonly RunTerminationReason $terminationReason = RunTerminationReason::Normal,
        /**
         * The model that answered, when the provider reported one.
         *
         * @api
         */
        public readonly ?string $model = null,
        /**
         * The model's context window and output limit used for this run.
         *
         * @api
         */
        public readonly ?int $contextWindow = null,
        /** @api */
        public readonly ?int $maxOutputTokens = null,
        /**
         * One record per model call, nested agent calls included.
         *
         * @api
         *
         * @var list<array<string, mixed>>
         */
        public readonly array $calls = [],
    ) {}

    /** @api */
    public function __toString(): string
    {
        return $this->text;
    }

    /** @api */
    public function inputTokens(): int
    {
        return $this->usage['input_tokens'] ?? 0;
    }

    /** @api */
    public function outputTokens(): int
    {
        return $this->usage['output_tokens'] ?? 0;
    }
}
