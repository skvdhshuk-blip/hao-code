<?php

declare(strict_types=1);

namespace HaoCode\Services\Agent\Runtime;

use HaoAgent\Core\Loop\TurnLoop;
use HaoCode\Services\Agent\StreamingToolExecutor;
use HaoCode\Services\Permissions\PermissionMode;
use HaoCode\Tools\ToolUseContext;

/** SDK policy and resources shared by one run's model, answer and tool callbacks. */
final class AgentTurnState
{
    public array $malformedToolInputRetries = [];
    public int $totalMalformedToolInputRetries = 0;
    public int $incompleteResponseRetries = 0;
    public ?string $lastToolErrorFingerprint = null;
    public int $identicalToolErrorBatches = 0;
    public ?string $finalizationReason = null;
    public ?PermissionMode $permissionMode = null;
    public ?StreamingToolExecutor $executor = null;
    public bool $readReceiptBatchCommitted = false;

    public function __construct(
        public readonly TurnLoop $loop,
        public readonly string|array|null $userInput,
        public array $systemPrompt,
        public bool $answerOnly,
    ) {}

    public function release(?ToolUseContext $context, bool $cancelled): void
    {
        if ($this->executor === null) {
            return;
        }
        if (! $this->readReceiptBatchCommitted) {
            $context?->discardReadReceiptBatch();
        }
        // During abandoned streams a completion callback would suspend a closing Fiber.
        $this->executor->cleanup(notifyCompletion: ! $cancelled);
        $this->executor = null;
    }
}
