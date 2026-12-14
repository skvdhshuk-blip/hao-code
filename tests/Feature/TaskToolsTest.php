<?php

namespace Tests\Feature;

use HaoCode\Services\Agent\BackgroundAgentManager;
use HaoCode\Services\Session\SessionManager;
use HaoCode\Services\Task\TaskManager;
use HaoCode\Sdk\HumanActionRequest;
use HaoCode\Sdk\HumanInterrupt;
use HaoCode\Tools\ToolUseContext;
use Tests\TestCase;

/** Test fixtures that resolve collaborators at the test edge before constructing tools. */
class TaskCreateTool extends \HaoCode\Tools\Task\TaskCreateTool
{
    public function __construct() { parent::__construct(app(TaskManager::class)); }
}

class TaskGetTool extends \HaoCode\Tools\Task\TaskGetTool
{
    public function __construct()
    {
        parent::__construct(app(TaskManager::class), app(BackgroundAgentManager::class));
    }
}

class TaskListTool extends \HaoCode\Tools\Task\TaskListTool
{
    public function __construct()
    {
        parent::__construct(app(TaskManager::class), app(BackgroundAgentManager::class));
    }
}

class TaskUpdateTool extends \HaoCode\Tools\Task\TaskUpdateTool
{
    public function __construct() { parent::__construct(app(TaskManager::class)); }
}

class TaskStopTool extends \HaoCode\Tools\Task\TaskStopTool
{
    public function __construct()
    {
        parent::__construct(
            app(TaskManager::class),
            app(BackgroundAgentManager::class),
            app(SessionManager::class),
        );
    }
}

class TaskToolsTest extends TestCase
{
    private ToolUseContext $context;
    private TaskManager $manager;
    private string $tmpDir;
    private string $agentTmpDir;
    private string $sessionTmpDir;
    private BackgroundAgentManager $backgroundAgentManager;
    private SessionManager $sessionManager;

    protected function setUp(): void
    {
        parent::setUp();

        $this->context = new ToolUseContext(
            workingDirectory: sys_get_temp_dir(),
            sessionId: 'test',
        );

        // Create an isolated TaskManager with its own temp directory
        $this->tmpDir = sys_get_temp_dir() . '/task_tools_test_' . uniqid();
        mkdir($this->tmpDir, 0755, true);

        $this->manager = new TaskManager($this->tmpDir);

        $this->app->instance(TaskManager::class, $this->manager);

        $this->agentTmpDir = sys_get_temp_dir() . '/agent_tools_test_' . uniqid();
        mkdir($this->agentTmpDir, 0755, true);
        $this->backgroundAgentManager = new BackgroundAgentManager($this->agentTmpDir);
        $this->app->instance(BackgroundAgentManager::class, $this->backgroundAgentManager);

        $this->sessionTmpDir = sys_get_temp_dir().'/session_tools_test_'.uniqid();
        mkdir($this->sessionTmpDir, 0755, true);
        config(['haocode.session_path' => $this->sessionTmpDir]);
        $this->sessionManager = new SessionManager(sessionPath: $this->sessionTmpDir);
        $this->app->instance(SessionManager::class, $this->sessionManager);
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        foreach (glob($this->tmpDir.'/*') ?: [] as $file) {
            @unlink($file);
        }
        @rmdir($this->tmpDir);
        foreach (glob($this->agentTmpDir . '/*') ?: [] as $agentFile) {
            @unlink($agentFile);
        }
        @rmdir($this->agentTmpDir);
        foreach (glob($this->sessionTmpDir.'/*') ?: [] as $sessionFile) {
            @unlink($sessionFile);
        }
        @rmdir($this->sessionTmpDir);
    }

    // ─── TaskCreateTool ───────────────────────────────────────────────────

    public function test_create_tool_returns_task_id(): void
    {
        $tool = new TaskCreateTool;
        $result = $tool->call([
            'subject' => 'Write tests',
            'activeForm' => 'Writing tests',
        ], $this->context);

        $this->assertFalse($result->isError);
        $this->assertStringContainsString('task_', $result->output);
    }

    public function test_create_tool_output_includes_subject(): void
    {
        $tool = new TaskCreateTool;
        $result = $tool->call([
            'subject' => 'Fix the authentication bug',
            'activeForm' => 'Fixing auth',
        ], $this->context);

        $this->assertStringContainsString('Fix the authentication bug', $result->output);
    }

    public function test_create_tool_output_includes_pending_status(): void
    {
        $tool = new TaskCreateTool;
        $result = $tool->call([
            'subject' => 'New task',
            'activeForm' => 'Working',
        ], $this->context);

        $this->assertStringContainsString('pending', $result->output);
    }

    public function test_create_tool_persists_task_to_manager(): void
    {
        $tool = new TaskCreateTool;
        $tool->call([
            'subject' => 'Persisted task',
            'activeForm' => 'Persisting',
        ], $this->context);

        $tasks = $this->manager->list();
        $this->assertCount(1, $tasks);
        $this->assertSame('Persisted task', $tasks[0]->subject);
    }

    public function test_tasks_created_by_tools_are_scoped_to_the_creating_session(): void
    {
        (new TaskCreateTool)->call(['subject' => 'private task', 'activeForm' => 'working'], $this->context);
        $task = $this->manager->list()[0];
        $other = new ToolUseContext($this->tmpDir, 'other-session');
        $this->assertStringNotContainsString('private task', (new TaskListTool)->call([], $other)->output);
        $this->assertTrue((new TaskGetTool)->call(['id' => $task->id], $other)->isError);
        $this->assertTrue((new TaskStopTool)->call(['id' => $task->id], $other)->isError);
        $this->assertTrue((new TaskUpdateTool)->call(['id' => $task->id, 'status' => 'completed'], $other)->isError);
        $this->assertSame('pending', $this->manager->get($task->id)->status);
        $this->assertFalse((new TaskGetTool)->call(['id' => $task->id], $this->context)->isError);
    }

    public function test_create_tool_is_not_read_only(): void
    {
        $this->assertFalse((new TaskCreateTool)->isReadOnly([]));
    }

    // ─── TaskGetTool ──────────────────────────────────────────────────────

    public function test_get_tool_returns_task_details(): void
    {
        $task = $this->manager->create('My task', 'Working on it', 'Some details');
        $tool = new TaskGetTool;

        $result = $tool->call(['id' => $task->id], $this->context);

        $this->assertFalse($result->isError);
        $this->assertStringContainsString('My task', $result->output);
        $this->assertStringContainsString('Working on it', $result->output);
        $this->assertStringContainsString('Some details', $result->output);
    }

    public function test_get_tool_includes_age(): void
    {
        $task = $this->manager->create('Timed task', 'Timing');
        $tool = new TaskGetTool;

        $result = $tool->call(['id' => $task->id], $this->context);

        $this->assertStringContainsString('Age:', $result->output);
    }

    public function test_get_tool_returns_error_for_unknown_id(): void
    {
        $tool = new TaskGetTool;
        $result = $tool->call(['id' => 'task_nonexistent_xyz'], $this->context);

        $this->assertTrue($result->isError);
        $this->assertStringContainsString('not found', $result->output);
    }

    public function test_get_tool_is_read_only(): void
    {
        $this->assertTrue((new TaskGetTool)->isReadOnly([]));
    }

    public function test_get_tool_includes_background_agent_metadata(): void
    {
        $pid = getmypid();
        $this->assertNotFalse($pid);

        $task = $this->manager->createWithId('agent_demo', 'Repo agent', 'Running');
        $this->backgroundAgentManager->create('agent_demo', 'Inspect repo', 'Explore', 'Repo agent', $pid);
        $this->backgroundAgentManager->markRunning('agent_demo');

        $result = (new TaskGetTool)->call(['id' => $task->id], $this->context);

        $this->assertStringContainsString('Agent status: running', $result->output);
        $this->assertStringContainsString("PID: {$pid}", $result->output);
        $this->assertStringContainsString('Pending messages: 0', $result->output);
    }

    public function test_get_tool_marks_a_terminal_result_as_already_delivered(): void
    {
        $task = $this->manager->createWithId('agent_polled', 'Repo agent', 'Running');
        $this->backgroundAgentManager->create(
            'agent_polled', 'Inspect repo', 'Explore', 'Repo agent', null, null, null, 'test-session',
        );
        $this->backgroundAgentManager->markCompleted('agent_polled', 'the finding');

        (new TaskGetTool)->call(['id' => $task->id], $this->context);

        // Polling the result counts as delivery, so the automatic completion
        // notice must not repeat it on the next turn.
        $this->assertSame([], $this->backgroundAgentManager->claimCompletionNotices('test-session'));
    }

    public function test_get_tool_does_not_suppress_the_notice_for_a_running_agent(): void
    {
        $task = $this->manager->createWithId('agent_live', 'Repo agent', 'Running');
        $this->backgroundAgentManager->create(
            'agent_live', 'Inspect repo', 'Explore', 'Repo agent', null, null, null, 'test-session',
        );
        $this->backgroundAgentManager->markRunning('agent_live');

        (new TaskGetTool)->call(['id' => $task->id], $this->context);
        $this->backgroundAgentManager->markCompleted('agent_live', 'finished later');

        $claimed = $this->backgroundAgentManager->claimCompletionNotices('test-session');

        $this->assertCount(1, $claimed);
        $this->assertSame('agent_live', $claimed[0]['id']);
    }

    // ─── TaskListTool ─────────────────────────────────────────────────────

    public function test_list_tool_says_no_tasks_when_empty(): void
    {
        $tool = new TaskListTool;
        $result = $tool->call([], $this->context);

        $this->assertFalse($result->isError);
        $this->assertStringContainsString('No tasks', $result->output);
    }

    public function test_list_tool_shows_all_tasks(): void
    {
        $this->manager->create('Task Alpha', 'Doing Alpha');
        $this->manager->create('Task Beta', 'Doing Beta');

        $result = (new TaskListTool)->call([], $this->context);

        $this->assertStringContainsString('Task Alpha', $result->output);
        $this->assertStringContainsString('Task Beta', $result->output);
    }

    public function test_list_tool_shows_task_count(): void
    {
        $this->manager->create('One', 'First');
        $this->manager->create('Two', 'Second');
        $this->manager->create('Three', 'Third');

        $result = (new TaskListTool)->call([], $this->context);

        $this->assertStringContainsString('(3)', $result->output);
    }

    public function test_list_tool_filters_by_status(): void
    {
        $t = $this->manager->create('Work', 'Working');
        $this->manager->update($t->id, 'completed');
        $this->manager->create('Pending', 'Waiting');

        $result = (new TaskListTool)->call(['status' => 'pending'], $this->context);

        $this->assertStringContainsString('Pending', $result->output);
        $this->assertStringNotContainsString('Work', $result->output);
    }

    public function test_list_tool_is_read_only(): void
    {
        $this->assertTrue((new TaskListTool)->isReadOnly([]));
    }

    // ─── TaskUpdateTool ───────────────────────────────────────────────────

    public function test_update_tool_changes_task_status(): void
    {
        $task = $this->manager->create('Update me', 'Updating');
        $tool = new TaskUpdateTool;

        $result = $tool->call([
            'id' => $task->id,
            'status' => 'in_progress',
        ], $this->context);

        $this->assertFalse($result->isError);
        $this->assertStringContainsString('in_progress', $result->output);

        $updated = $this->manager->get($task->id);
        $this->assertSame('in_progress', $updated->status);
    }

    public function test_update_tool_sets_result(): void
    {
        $task = $this->manager->create('Finishing', 'Completing');
        $tool = new TaskUpdateTool;

        $result = $tool->call([
            'id' => $task->id,
            'status' => 'completed',
            'result' => 'All tests passed',
        ], $this->context);

        $this->assertFalse($result->isError);
        $updated = $this->manager->get($task->id);
        $this->assertSame('All tests passed', $updated->result);
    }

    public function test_update_tool_returns_error_for_unknown_id(): void
    {
        $result = (new TaskUpdateTool)->call([
            'id' => 'task_unknown_999',
            'status' => 'completed',
        ], $this->context);

        $this->assertTrue($result->isError);
        $this->assertStringContainsString('not found', $result->output);
    }

    public function test_update_tool_is_not_read_only(): void
    {
        $this->assertFalse((new TaskUpdateTool)->isReadOnly([]));
    }

    // ─── TaskStopTool ─────────────────────────────────────────────────────

    public function test_stop_tool_marks_task_stopped(): void
    {
        $task = $this->manager->create('Long task', 'Running');
        $result = (new TaskStopTool)->call(['id' => $task->id], $this->context);

        $this->assertFalse($result->isError);
        $this->assertStringContainsString('stopped', strtolower($result->output));

        $stopped = $this->manager->get($task->id);
        $this->assertSame('stopped', $stopped->status);
        $this->assertSame('Stopped by user', $stopped->result);
    }

    public function test_stop_tool_returns_error_for_unknown_id(): void
    {
        $result = (new TaskStopTool)->call(['id' => 'task_no_such'], $this->context);

        $this->assertTrue($result->isError);
        $this->assertStringContainsString('not found', $result->output);
    }

    public function test_stop_tool_is_not_read_only(): void
    {
        $this->assertFalse((new TaskStopTool)->isReadOnly([]));
    }

    public function test_stop_tool_requests_background_agent_shutdown(): void
    {
        $this->manager->createWithId('agent_demo', 'Repo agent', 'Running');
        $this->backgroundAgentManager->create('agent_demo', 'Inspect repo', 'Explore');
        $this->backgroundAgentManager->markRunning('agent_demo');

        $result = (new TaskStopTool)->call(['id' => 'agent_demo'], $this->context);

        $this->assertFalse($result->isError);
        $this->assertStringContainsString('Stop requested', $result->output);
        $this->assertTrue($this->backgroundAgentManager->isStopRequested('agent_demo'));
    }

    public function test_stop_tool_cancels_waiting_interrupt_instead_of_setting_orphan_stop_flag(): void
    {
        $this->manager->createWithId('agent_demo', 'Repo agent', 'Running');
        $this->backgroundAgentManager->create('agent_demo', 'Inspect repo', 'Explore');
        $interrupt = new HumanInterrupt(
            'int-child',
            $this->sessionManager->getSessionId(),
            [new HumanActionRequest('call-1', 'Bash', [], 'Review')],
            date('c'),
            'agent_demo',
        );
        $this->sessionManager->recordPendingInterrupt(
            $interrupt->toArray(),
            ['assistant_message' => ['role' => 'assistant', 'content' => []]],
        );
        $this->backgroundAgentManager->markWaitingForInput('agent_demo', $interrupt);

        $result = (new TaskStopTool)->call(['id' => 'agent_demo'], $this->context);

        $this->assertFalse($result->isError);
        $this->assertStringContainsString('pending interrupt was cancelled', $result->output);
        $this->assertSame('stopped', $this->backgroundAgentManager->get('agent_demo')['status']);
        $this->assertFalse($this->backgroundAgentManager->isStopRequested('agent_demo'));
        $this->assertSame('stopped', $this->manager->get('agent_demo')->status);
        $this->assertSame(
            'interrupt_cancelled',
            $this->sessionManager->getInterruptState(
                $this->sessionManager->getSessionId(),
                'int-child',
            )['type'],
        );
    }
}
