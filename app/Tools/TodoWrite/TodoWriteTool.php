<?php

namespace HaoCode\Tools\TodoWrite;

use HaoCode\Tools\BaseTool;
use HaoCode\Tools\ToolInputSchema;
use HaoCode\Tools\ToolResult;
use HaoCode\Tools\ToolUseContext;

class TodoWriteTool extends BaseTool
{
    public function name(): string
    {
        return 'TodoWrite';
    }

    public function description(): string
    {
        return <<<DESC
Show the current plan as a checklist in this conversation. Use TaskCreate for a persistent TaskList entry.

Usage notes:
- Use this tool proactively for complex multi-step tasks
- Each task should have both a content (imperative) and activeForm (present continuous) form
- Only ONE task should be in_progress at a time
- Mark tasks complete IMMEDIATELY after finishing
- If there is nothing meaningful to track, skip TodoWrite instead of sending a placeholder update
DESC;
    }

    public function inputSchema(): ToolInputSchema
    {
        return ToolInputSchema::make([
            'type' => 'object',
            'properties' => [
                'todos' => [
                    'type' => 'array',
                    'description' => 'The updated todo list',
                    'items' => [
                        'type' => 'object',
                        'properties' => [
                            'content' => ['type' => 'string', 'description' => 'What needs to be done'],
                            'status' => ['type' => 'string', 'enum' => ['pending', 'in_progress', 'completed'], 'description' => 'Task status'],
                            'activeForm' => ['type' => 'string', 'description' => 'Present continuous form'],
                        ],
                        'required' => ['content', 'status', 'activeForm'],
                    ],
                ],
            ],
            'required' => ['todos'],
        ]);
    }

    public function call(array $input, ToolUseContext $context): ToolResult
    {
        $todos = $input['todos'];
        if (count(array_filter($todos, static fn (array $todo): bool => $todo['status'] === 'in_progress')) > 1) {
            return ToolResult::error('Only one todo can be in progress at a time.');
        }

        $output = "Todo list updated:\n";
        foreach ($todos as $i => $todo) {
            $num = $i + 1;
            $status = match ($todo['status']) {
                'completed' => '✓',
                'in_progress' => '→',
                default => '○',
            };
            $output .= "  {$status} {$num}. {$todo['content']}\n";
        }

        return ToolResult::success($output, data: ['todos' => $todos]);
    }

    public function isReadOnly(array $input): bool
    {
        return true;
    }
}
