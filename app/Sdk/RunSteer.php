<?php

declare(strict_types=1);

namespace HaoCode\Sdk;

/**
 * Messages a host hands a run that is already in progress.
 *
 * `steer()` stops the current model stream and is read at the next safe
 * point. `queue()` waits until the model would otherwise finish. Neither is
 * inserted between a tool call and its tool result.
 *
 * Safe points are: before a model call, after a tool batch is recorded, and
 * after a text reply that would otherwise end the run.
 *
 * @api
 */
final class RunSteer
{
    /** @var list<string> */
    private array $steers = [];

    /** @var list<string> */
    private array $queued = [];

    private bool $preempt = false;

    /** @var callable(self): void|null */
    private $poller;

    /**
     * @param  callable(self): void|null  $poller  Host hook consulted at each safe point.
     *                                            It may call steer() or queue().
     */
    public function __construct(?callable $poller = null)
    {
        $this->poller = $poller;
    }

    /** Interrupt the current model stream and deliver this text at the next safe point. */
    public function steer(string $text): void
    {
        $text = trim($text);
        if ($text === '') {
            return;
        }
        $this->steers[] = $text;
        $this->preempt = true;
    }

    /** Deliver this text only when the run would otherwise end. Does not interrupt. */
    public function queue(string $text): void
    {
        $text = trim($text);
        if ($text === '') {
            return;
        }
        $this->queued[] = $text;
    }

    /** Let the host drain an external channel into this inbox. */
    public function poll(): void
    {
        if ($this->poller !== null) {
            ($this->poller)($this);
        }
    }

    public function isPreemptRequested(): bool
    {
        return $this->preempt;
    }

    /** Clear the interrupt flag. The steered text stays until drainSteers(). */
    public function takePreempt(): bool
    {
        $requested = $this->preempt;
        $this->preempt = false;

        return $requested;
    }

    public function drainSteers(): ?string
    {
        if ($this->steers === []) {
            return null;
        }
        $text = implode("\n\n", $this->steers);
        $this->steers = [];
        $this->preempt = false;

        return $text;
    }

    public function drainQueue(): ?string
    {
        if ($this->queued === []) {
            return null;
        }
        $text = implode("\n\n", $this->queued);
        $this->queued = [];

        return $text;
    }
}
