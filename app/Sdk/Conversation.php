<?php

namespace HaoCode\Sdk;

use HaoCode\Services\Agent\AgentLoop;
use HaoCode\Services\Agent\AgentLoopFactory;
use HaoCode\Services\Agent\MessageHistory;
use HaoCode\Services\Api\StreamingClient;
use HaoCode\Services\Session\SessionManager;

/**
 * Multi-turn conversation handle.
 *
 * Maintains a persistent AgentLoop so subsequent send() calls
 * share the same message history and session.
 *
 * @api
 */
class Conversation
{
    use ConversationConstructConcern;
    use ConversationStreamResumeInterruptConcern;
    use ConversationGetTurnCountConcern;

    private AgentLoop $loop;

    private bool $closed = false;

    private int $turnCount = 0;

    private SdkRun $run;

    private bool $snapshotRestored = false;

    private bool $operationActive = false;

    /**
     * The agent definition backing this conversation, normalized from the
     * constructor config via {@see Agent::fromConfig()}. Everything that
     * defines the agent (model, tools, prompts, permissions, sandbox,
     * headers) is owned by this object; session/resume concerns stay on
     * the Conversation itself.
     */
    private readonly Agent $agent;

    /**
     * Per-run execution options (callbacks, persistence, budget, cwd),
     * derived from the same constructor config.
     */
    private readonly RunOptions $options;

    /**
     * What the next turn would send now: the system prompt blocks and the
     * tool definitions, without contacting the provider.
     *
     * @return array{system: array<int, array<string, mixed>>, tools: array<int, array<string, mixed>>}
     * @api
     */
    public function previewPrompt(): array
    {
        $this->beginOperation();
        try {
            return $this->loop->previewPrompt();
        } finally {
            $this->endOperation();
        }
    }

    /**
     * Share a steer inbox with this conversation's loop.
     *
     * @api
     */
    public function attachRunSteer(RunSteer $steer): void
    {
        $this->loop->attachRunSteer($steer);
    }
}
