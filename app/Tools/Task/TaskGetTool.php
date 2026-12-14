<?php

namespace HaoCode\Tools\Task;

use HaoCode\Services\Agent\BackgroundAgentManager;
use HaoCode\Services\Task\TaskManager;
use HaoCode\Tools\BaseTool;
use HaoCode\Tools\ToolInputSchema;
use HaoCode\Tools\ToolResult;
use HaoCode\Tools\ToolUseContext;

class TaskGetTool extends BaseTool
{
    public function __construct(
        private readonly TaskManager $taskManager,
        private readonly BackgroundAgentManager $backgroundAgentManager,
    ) {}

    public function name(): string { return 'TaskGet'; }

    public function description(): string
    {
        return 'Get details of a specific task by its ID.';
    }

    public function inputSchema(): ToolInputSchema
    {
        return ToolInputSchema::make([
            'type' => 'object',
            'properties' => [
                'id' => ['type' => 'string', 'description' => 'The task ID'],
            ],
            'required' => ['id'],
        ]);
    }

    public function call(array $input, ToolUseContext $context): ToolResult
    {
        $task = $this->taskManager->get($input['id'], $context->sessionId);

        if (!$task) {
            return ToolResult::error("Task not found: {$input['id']}");
        }

        $agent = $this->backgroundAgentManager->refreshStatus($task->id);
        if (($agent['status'] ?? null) === 'dead') {
            // Refreshing a lost worker can transition its task to failed.
            $task = $this->taskManager->get($task->id, $context->sessionId) ?? $task;
        }
        $age = time() - $task->createdAt;
        $lines = [
            "Task: {$task->id}",
            "Subject: {$task->subject}",
            "Status: {$task->status}",
            "Active: {$task->activeForm}",
            "Age: {$age}s",
        ];

        if ($task->description) {
            $lines[] = "Description: {$task->description}";
        }

        if ($task->result && $agent === null) {
            $lines[] = "Result: {$task->result}";
        }
        if ($agent !== null) {
            $lines[] = "Agent status: {$agent['status']}";
            $currentResult = BackgroundAgentManager::currentResult($agent);
            $terminal = in_array($agent['status'] ?? '', BackgroundAgentManager::TERMINAL, true);
            if (($terminal || $currentResult !== null) && ! empty($agent['termination_reason'])) {
                $lines[] = "Termination: {$agent['termination_reason']}";
            }
            if (! empty($agent['pid'])) {
                $lines[] = "PID: {$agent['pid']}";
            }
            $lines[] = "Pending messages: " . ($agent['pending_messages'] ?? 0);
            if (! empty($agent['stop_requested'])) {
                $lines[] = 'Stop requested: yes';
            }
            if (! empty($agent['error'])) {
                $lines[] = "Agent error: {$agent['error']}";
            }
            if ($currentResult !== null && $currentResult !== '') {
                $lines[] = "Last response: {$currentResult}";
            }
            if ($terminal) {
                $acknowledge = fn () => $this->backgroundAgentManager->markCompletionNoticed(
                    $task->id, $agent['notice_id'] ?? null,
                );
                if ($context->turnInjections !== null) {
                    $context->turnInjections->trackDelivery('agent:'.$task->id, implode("\n", $lines), $acknowledge);
                } else {
                    $acknowledge();
                }
            }
        }

        return ToolResult::success(implode("\n", $lines));
    }

    public function isReadOnly(array $input): bool { return true; }

    public function isConcurrencySafe(array $input): bool { return false; }
}
