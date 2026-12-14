<?php

namespace HaoCode\Tools\Agent;

use HaoCode\Services\Agent\BackgroundAgentManager;
use HaoCode\Services\Agent\BackgroundAgentBusyException;
use HaoCode\Services\Agent\TeamManager;
use HaoCode\Tools\BaseTool;
use HaoCode\Tools\ToolInputSchema;
use HaoCode\Tools\ToolResult;
use HaoCode\Tools\ToolUseContext;

class SendMessageTool extends BaseTool
{
    public function __construct(
        private readonly BackgroundAgentManager $backgroundAgentManager,
        private readonly ?TeamManager $teamManager = null,
    ) {}

    public function name(): string
    {
        return 'SendMessage';
    }

    public function description(): string
    {
        return <<<DESC
Send a follow-up message to a background agent or broadcast to an entire team.

Use the target agent's ID as `to`. Messages are queued and processed by the
background agent in order, preserving its prior context.

To broadcast to all running members of a team, use `to: "team:<team_name>"`.
DESC;
    }

    public function inputSchema(): ToolInputSchema
    {
        return ToolInputSchema::make([
            'type' => 'object',
            'properties' => [
                'to' => [
                    'type' => 'string',
                    'maxLength' => 133,
                    'description' => 'Background agent ID returned by the Agent tool (for example: agent_ab12cd34)',
                ],
                'message' => [
                    'type' => 'string',
                    'minLength' => 1,
                    'description' => 'The follow-up instruction to deliver to the agent',
                ],
                'summary' => [
                    'type' => 'string',
                    'description' => 'Optional short summary shown alongside the queued message',
                ],
            ],
            'required' => ['to', 'message'],
        ]);
    }

    public function call(array $input, ToolUseContext $context): ToolResult
    {
        $to = $input['to'];

        // Team broadcast: "team:myteam"
        if (str_starts_with($to, 'team:')) {
            try {
                return $this->broadcastToTeam(
                    teamName: substr($to, 5),
                    message: $input['message'],
                    summary: $input['summary'] ?? null,
                    context: $context,
                );
            } catch (\InvalidArgumentException $e) {
                return ToolResult::error($e->getMessage());
            }
        }

        try {
            $agent = $this->backgroundAgentManager->refreshStatus($to);
        } catch (BackgroundAgentBusyException $e) {
            return $this->busyResult($e);
        } catch (\InvalidArgumentException $e) {
            return ToolResult::error($e->getMessage());
        }
        if ($agent === null) {
            return ToolResult::error("Background agent not found: {$to}");
        }

        if (in_array($agent['status'] ?? '', BackgroundAgentManager::TERMINAL, true)) {
            return ToolResult::error("Background agent {$to} is no longer running.");
        }
        if (($agent['status'] ?? null) === 'waiting_for_input') {
            return ToolResult::error(
                "Background agent {$to} is waiting for human input; resume the interrupt first.",
            );
        }

        try {
            $message = $this->backgroundAgentManager->queueMessage(
                id: $to,
                message: $input['message'],
                summary: $input['summary'] ?? null,
                from: $context->sessionId,
            );
        } catch (BackgroundAgentBusyException $e) {
            return $this->busyResult($e);
        } catch (\InvalidArgumentException $e) {
            return ToolResult::error($e->getMessage());
        }

        if ($message === null) {
            return ToolResult::error("Failed to queue a message for {$to}");
        }

        $summaryText = ! empty($message['summary']) ? "\nSummary: {$message['summary']}" : '';

        return ToolResult::success(
            "Queued message for {$to}.{$summaryText}\n".
            "Round: {$message['round']}\nPending messages: {$message['pending_messages']}",
            [
                'agentId' => $to,
                'pendingMessages' => $message['pending_messages'],
                'round' => $message['round'],
            ],
        );
    }

    private function broadcastToTeam(
        string $teamName,
        string $message,
        ?string $summary,
        ToolUseContext $context,
    ): ToolResult {
        if ($this->teamManager === null) {
            return ToolResult::error('Team broadcast requires an injected team manager.');
        }
        $team = $this->teamManager->get($teamName);

        if ($team === null) {
            return ToolResult::error("Team not found: {$teamName}");
        }

        $sent = 0;
        $rounds = [];
        $skipped = 0;

        foreach ($team['members'] ?? [] as $member) {
            $agentId = $member['agent_id'];
            $agent = $this->backgroundAgentManager->refreshStatus($agentId);

            if ($agent === null || in_array(
                $agent['status'] ?? '',
                [...BackgroundAgentManager::TERMINAL, 'waiting_for_input'],
                true,
            )) {
                $skipped++;

                continue;
            }

            try {
                $result = $this->backgroundAgentManager->queueMessage(
                    id: $agentId,
                    message: $message,
                    summary: $summary,
                    from: $context->sessionId,
                );
            } catch (BackgroundAgentBusyException $exception) {
                return $this->busyResult($exception);
            } catch (\InvalidArgumentException) {
                $result = null;
            }

            if ($result !== null) {
                $sent++;
                $rounds[$agentId] = $result['round'];
            } else {
                $skipped++;
            }
        }

        $total = count($team['members'] ?? []);

        return ToolResult::success(
            "Broadcast to team '{$teamName}': {$sent}/{$total} delivered, {$skipped} skipped.",
            ['teamName' => $teamName, 'sent' => $sent, 'skipped' => $skipped, 'rounds' => $rounds],
        );
    }

    public function isReadOnly(array $input): bool
    {
        return false;
    }

    private function busyResult(BackgroundAgentBusyException $exception): ToolResult
    {
        return ToolResult::error(
            $exception->getMessage(),
            $exception->metadata(),
            safeError: 'background_busy',
        );
    }
}
