<?php

namespace HaoCode\Services\Agent;

use HaoAgent\Core\Loop\TurnResponse;
use HaoAi\ModelEvent;
use HaoAi\Provider\StreamEvent;
use HaoAi\Usage;
use HaoCode\Tools\Structured\SubmitStructuredResultTool;

/** Adapt model content events to the SDK callbacks without losing tool block indices. */
class StreamProcessor extends \HaoAi\StreamProcessor implements TurnResponse
{
    private ?float $firstOutputAt = null;
    private ?Usage $usage = null;

    public function __construct(
        ?callable $onTextDelta = null,
        ?callable $onToolBlockComplete = null,
        ?callable $onThinkingDelta = null,
    ) {
        // Keep the JSON object/list distinction for structured answers.
        parent::__construct([SubmitStructuredResultTool::NAME]);
        if (method_exists($this, 'setOnModelEvent')) {
            $this->setOnModelEvent(static function (ModelEvent $event) use ($onTextDelta, $onToolBlockComplete, $onThinkingDelta): void {
                if ($event->type === 'text_delta' && $onTextDelta !== null) {
                    $onTextDelta($event->text);
                } elseif ($event->type === 'thinking_delta' && $onThinkingDelta !== null) {
                    $onThinkingDelta($event->text);
                } elseif ($event->type === 'tool_call' && $onToolBlockComplete !== null) {
                    $onToolBlockComplete($event->toolCall->toArray(), $event->blockIndex);
                }
            });

            return;
        }

        // hao-ai v0.1.0 predates the unified content event listener.
        if ($onTextDelta !== null) {
            $this->setOnTextDelta($onTextDelta);
        }
        if ($onToolBlockComplete !== null) {
            $this->setOnToolBlockComplete($onToolBlockComplete);
        }
        if ($onThinkingDelta !== null) {
            $this->setOnThinkingDelta($onThinkingDelta);
        }
    }

    public function processEvent(StreamEvent $event): void
    {
        if ($this->firstOutputAt === null && in_array($event->type, ['content_block_start', 'content_block_delta'], true)) {
            $this->firstOutputAt = microtime(true);
        }
        $this->usage = null;
        parent::processEvent($event);
    }

    public function reset(): void
    {
        parent::reset();
        $this->firstOutputAt = null;
        $this->usage = null;
    }

    public function usage(): Usage
    {
        return $this->usage ??= Usage::fromArray($this->getUsage());
    }

    public function firstOutputAt(): ?float
    {
        return $this->firstOutputAt;
    }
}
