<?php

declare(strict_types=1);

namespace Tests\Feature;

use HaoCode\Contracts\RunTerminationReason;
use HaoCode\Sdk\AbortController;
use HaoCode\Sdk\Agent;
use HaoCode\Sdk\HaoCode;
use HaoCode\Sdk\HaoCodeConfig;
use HaoCode\Sdk\HumanDecision;
use HaoCode\Sdk\HumanInterruptException;
use HaoCode\Sdk\RunSteer;
use HaoCode\Sdk\SdkSkill;
use HaoCode\Services\Agent\BackgroundAgentManager;
use HaoCode\Support\Runtime\SdkRuntime;
use Symfony\Component\HttpClient\Response\MockResponse;
use Tests\Support\MockAnthropicSse;

trait SdkE2ETestTestToolLifecycleConcern
{
    public function test_stream_reports_the_budget_warning_separately_from_exhaustion(): void
    {
        $model = 'claude-sonnet-4-6';
        $this->bootWithMock([MockAnthropicSse::textResponse('x', model: $model)], model: $model);
        $events = iterator_to_array(HaoCode::stream('report', new HaoCodeConfig(
            cwd: $this->projectDir, maxBudgetUsd: 0.000130,
        )), false);
        $warning = array_values(array_filter($events, fn ($event) => $event->type === 'budget_warning'));
        $this->assertCount(1, $warning);
        $this->assertEqualsWithDelta(0.000111, $warning[0]->cost, 0.00000001);
        $this->assertSame(RunTerminationReason::Normal, end($events)->terminationReason);
        $this->assertTrue(end($events)->usage['budget_warning']);
    }

    public function test_host_can_verify_a_goal_without_an_extra_model_call_and_reject_an_unmet_goal(): void
    {
        $this->bootWithMock([
            MockAnthropicSse::textResponse('evidence'),
            MockAnthropicSse::textResponse('unsupported claim'),
        ]);
        $config = new HaoCodeConfig(
            cwd: $this->projectDir, goal: 'match evidence', ephemeral: false, goalVerificationRounds: 0,
            goalVerifier: static fn (string $goal, string $text): bool => $goal === 'match evidence' && $text === 'evidence',
        );
        $success = HaoCode::query('check', $config);
        $this->assertSame('verified', $success->usage['goal_status']);
        $this->assertSame('verified', HaoCode::getGoalState($success->sessionId)['status']);
        $failure = HaoCode::query('check again', $config);
        $this->assertSame(RunTerminationReason::GoalUnmet, $failure->terminationReason);
        $this->assertSame('unmet', $failure->usage['goal_status']);
        $this->assertSame(1, $failure->usage['goal_checks']);
    }

    public function test_host_verification_survives_approval_without_resetting_the_retry_limit(): void
    {
        file_put_contents($this->projectDir.'/notes.txt', 'missing');
        $this->bootWithMock([
            MockAnthropicSse::textResponse('draft'),
            function (array $payload): MockResponse {
                $this->assertStringContainsString('need notes', json_encode($payload['messages']));
                return MockAnthropicSse::toolUseResponse('read', 'Read', ['file_path' => 'notes.txt']);
            },
            MockAnthropicSse::textResponse('still incomplete'),
        ]);
        $config = new HaoCodeConfig(
            cwd: $this->projectDir, goal: 'include evidence', ephemeral: false,
            allowedTools: ['Read'], hitlMode: 'ask', interruptOn: ['Read' => true],
            goalVerifier: static fn (): string => 'need notes',
        );
        try {
            HaoCode::query('check', $config);
            $this->fail('Expected approval.');
        } catch (HumanInterruptException $e) {
            $interrupt = $e->interrupt;
        }
        $state = HaoCode::getGoalState($interrupt->sessionId);
        $this->assertSame('pending_approval', $state['status']);
        $this->assertSame(1, $state['rounds_used']);
        $approve = [HumanDecision::approve('read')];
        try {
            HaoCode::resumeInterrupt($interrupt->sessionId, $interrupt->id, $approve, new HaoCodeConfig(
                cwd: $this->projectDir, allowedTools: ['Read'], ephemeral: false,
            ));
            $this->fail('Restoring without the host verifier must fail before consuming approval.');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('goalVerifier', $e->getMessage());
        }
        $result = HaoCode::resumeInterrupt($interrupt->sessionId, $interrupt->id, $approve, $config);
        $this->assertSame(RunTerminationReason::GoalUnmet, $result->terminationReason);
        $this->assertSame(2, $result->usage['goal_checks']);
        $this->assertSame(1, HaoCode::getGoalState($interrupt->sessionId)['rounds_used']);
    }

    public function test_limit_final_answer_drains_queued_work_and_checks_the_goal_without_tools(): void
    {
        file_put_contents($this->projectDir.'/notes.txt', 'evidence');
        $this->bootWithMock([
            MockAnthropicSse::toolUseResponse('read', 'Read', ['file_path' => 'notes.txt']),
            MockAnthropicSse::textResponse('first draft'),
            function (array $payload): MockResponse {
                $this->assertStringContainsString('queued detail', json_encode($payload['messages']));
                $this->assertEmpty($payload['tools'] ?? []);
                return MockAnthropicSse::textResponse('updated draft');
            },
            function (array $payload): MockResponse {
                $this->assertStringContainsString('[haocode:goal-check]', json_encode($payload['messages']));
                $this->assertEmpty($payload['tools'] ?? []);
                return MockAnthropicSse::textResponse('checked draft');
            },
        ]);
        $conversation = HaoCode::conversation(new HaoCodeConfig(
            cwd: $this->projectDir, allowedTools: ['Read'], goal: 'include evidence', maxTurns: 1,
        ));
        $steer = new RunSteer();
        $steer->queue('queued detail');
        $conversation->attachRunSteer($steer);
        try {
            $result = $conversation->send('read notes');
            $this->assertSame('checked draft', $result->text);
            $this->assertSame('self_reviewed', $result->usage['goal_status']);
            $this->assertSame(RunTerminationReason::TurnLimit, $result->terminationReason);
            $this->assertNull($steer->drainQueue());
        } finally {
            $conversation->close();
        }
    }

    public function test_submitted_answer_is_reviewed_with_only_the_submission_tool(): void
    {
        $this->bootWithMock([
            MockAnthropicSse::toolUseResponse('draft', 'SubmitStructuredResult', ['status' => 'draft']),
            function (array $payload): MockResponse {
                $this->assertSame(['SubmitStructuredResult'], array_column($payload['tools'], 'name'));
                $this->assertStringContainsString('[haocode:goal-check]', json_encode($payload['messages']));
                return MockAnthropicSse::toolUseResponse('checked', 'SubmitStructuredResult', ['status' => 'ok']);
            },
        ]);
        $result = HaoCode::structured('report', [
            'type' => 'object', 'required' => ['status'], 'properties' => ['status' => ['type' => 'string']],
        ], new HaoCodeConfig(cwd: $this->projectDir, goal: 'include status', allowedTools: ['Write'], maxTurns: 1));

        $this->assertSame('ok', $result->status);
        $this->assertSame('self_reviewed', $result->queryResult->usage['goal_status']);
    }

    public function test_failed_request_before_delivery_does_not_consume_background_completion(): void
    {
        $this->bootWithMock([
            function (array $payload): MockResponse {
                $this->assertSame(1, substr_count(json_encode($payload['messages']), 'BG_EVIDENCE'));
                return MockAnthropicSse::textResponse('received');
            },
            function (array $payload): MockResponse {
                $this->assertSame(1, substr_count(json_encode($payload['messages']), 'BG_EVIDENCE'));
                return MockAnthropicSse::textResponse('finished');
            },
        ]);
        $config = new HaoCodeConfig(cwd: $this->projectDir, allowedTools: ['Agent'], ephemeral: false);
        $conversation = HaoCode::conversation($config);
        $id = $conversation->getSessionId();
        $agents = SdkRuntime::app(BackgroundAgentManager::class);
        $agents->create('worker12', 'job', 'Explore', ownerRunId: $id);
        $agents->markCompleted('worker12', 'BG_EVIDENCE');
        $conversation->attachRunSteer(new RunSteer(fn () => throw new \RuntimeException('host failed')));
        try {
            $conversation->send('first');
            $this->fail('Expected the host to stop before the first request.');
        } catch (\RuntimeException $e) {
            $this->assertSame('host failed', $e->getMessage());
        } finally {
            $conversation->close();
        }

        $this->assertNull($agents->get('worker12')['completion_notified_at']);
        $conversation = HaoCode::resume($id, $config);
        try {
            $this->assertSame('received', $conversation->send('retry')->text);
            $this->assertIsInt($agents->get('worker12')['completion_notified_at']);
            $this->assertSame('finished', $conversation->send('next')->text);
        } finally {
            $conversation->close();
        }
    }

    public function test_child_agent_budget_exhaustion_reaches_the_tool_event(): void
    {
        $model = 'claude-sonnet-4-6';
        $this->bootWithMock([
            MockAnthropicSse::toolUseResponse('child', 'Inspector', ['task' => 'inspect'], model: $model),
            MockAnthropicSse::textResponse(str_repeat('x', 80), model: $model),
        ], model: $model);
        $child = new Agent(name: 'child', allowedTools: []);
        $events = iterator_to_array(HaoCode::stream('delegate', new HaoCodeConfig(
            cwd: $this->projectDir, allowedTools: ['Inspector'], permissionMode: 'bypass_permissions',
            tools: [$child->asTool('Inspector', 'Inspect a task.')], maxBudgetUsd: 0.0005,
        )), false);
        $tool = current(array_filter($events, fn ($event) => $event->type === 'tool_result'));
        $this->assertTrue($tool->toolIsError);
        $this->assertSame(RunTerminationReason::BudgetExhausted, $tool->terminationReason);
        $this->assertSame(RunTerminationReason::BudgetExhausted, end($events)->terminationReason);
        $this->assertCount(1, array_filter($events, static fn ($event) => $event->type === 'budget_warning'));
    }

    public function test_an_agent_tool_checks_its_own_goal_and_reports_failure_to_the_parent(): void
    {
        $this->bootWithMock([
            MockAnthropicSse::toolUseResponse('child', 'Inspector', ['task' => 'inspect']),
            MockAnthropicSse::textResponse('incomplete'),
            MockAnthropicSse::textResponse('report incomplete'),
        ]);
        $child = new Agent(
            name: 'child', goal: 'collect proof', goalVerificationRounds: 0,
            goalVerifier: static fn (string $goal, string $answer): bool => $answer === 'proof',
        );
        $events = iterator_to_array(HaoCode::stream('delegate', new HaoCodeConfig(
            cwd: $this->projectDir, allowedTools: ['Inspector'], permissionMode: 'bypass_permissions',
            tools: [$child->asTool('Inspector', 'Inspect a task.')],
            goal: 'report accurately', goalVerificationRounds: 0,
            goalVerifier: static fn (string $goal, string $answer): bool => $answer === 'report incomplete',
        )), false);
        $tool = current(array_filter($events, fn ($event) => $event->type === 'tool_result'));
        $this->assertSame(RunTerminationReason::GoalUnmet, $tool->terminationReason);
        $this->assertTrue($tool->toolIsError);
        $this->assertSame('verified', end($events)->usage['goal_status']);
        $this->assertSame(1, end($events)->usage['goal_checks']);
    }

    public function test_a_paused_agent_tool_resumes_its_own_check_before_returning_to_its_parent(): void
    {
        file_put_contents($this->projectDir.'/notes.txt', 'unconfirmed');
        $model = 'claude-sonnet-4-6';
        $this->bootWithMock([
            MockAnthropicSse::toolUseResponse('child', 'Inspector', ['task' => 'inspect'], model: $model),
            MockAnthropicSse::toolUseResponse('read', 'Read', ['file_path' => 'notes.txt'], model: $model),
            MockAnthropicSse::toolUseResponse('mode', 'Config', ['key' => 'permission_mode'], model: $model),
            function (array $payload) use ($model): MockResponse {
                $this->assertSame('permission_mode = default', MockAnthropicSse::lastToolResultText($payload));
                return MockAnthropicSse::textResponse('incomplete', model: $model);
            },
            function (array $payload) use ($model): MockResponse {
                $this->assertStringContainsString('goal_unmet', MockAnthropicSse::lastToolResultText($payload));
                $this->assertTrue(end($payload['messages'])['content'][0]['is_error']);
                return MockAnthropicSse::textResponse('report incomplete', model: $model);
            },
        ], model: $model);
        $child = new Agent(
            name: 'child', goal: 'collect proof', goalVerificationRounds: 0,
            goalVerifier: static fn (string $goal, string $answer): bool => $answer === 'proof',
            ephemeral: false, allowedTools: ['Read', 'Config'],
        );
        $config = new HaoCodeConfig(
            cwd: $this->projectDir, allowedTools: ['Inspector', 'Read', 'Config'], permissionMode: 'bypass_permissions',
            tools: [$child->asTool('Inspector', 'Inspect a task.')],
            ephemeral: false, hitlMode: 'ask', interruptOn: ['Read' => true],
            goal: 'report accurately', goalVerificationRounds: 0,
            goalVerifier: static fn (string $goal, string $answer): bool => $answer === 'report incomplete',
        );
        try {
            HaoCode::query('delegate', $config);
            $this->fail('Expected child interrupt.');
        } catch (HumanInterruptException $e) {
            $interrupt = $e->interrupt;
        }
        $result = HaoCode::resumeInterrupt($interrupt->sessionId, $interrupt->id, [HumanDecision::approve('read')], $config);
        $this->assertSame('verified', $result->usage['goal_status']);
        $this->assertSame('unmet', HaoCode::getGoalState($interrupt->sessionId)['status']);
        // Three tool calls (64 each) and two text answers (32 each), counted once.
        $this->assertSame(256, $result->inputTokens());
        $this->assertSame([64, 32, 32], array_column($result->calls, 'input_tokens'));
        $this->assertSame(3 + strlen('incomplete') + strlen('report incomplete'), $result->outputTokens());
        $this->assertEqualsWithDelta((256 * 3 + $result->outputTokens() * 15) / 1_000_000, $result->cost, 0.0000001);
    }

    public function test_enter_plan_enforces_read_only_and_auto_exit_survives_budget_binding(): void
    {
        $this->bootWithMock([
            MockAnthropicSse::toolUseResponse('enter', 'EnterPlanMode', []),
            MockAnthropicSse::toolUseResponse('write', 'Write', ['file_path' => 'blocked.txt', 'content' => 'x']),
            function (array $payload): MockResponse {
                $this->assertStringContainsString('Permission denied', MockAnthropicSse::lastToolResultText($payload));
                return MockAnthropicSse::toolUseResponse('exit', 'ExitPlanMode', ['plan' => 'approved example']);
            },
            MockAnthropicSse::toolUseResponse('check', 'Config', ['key' => 'permission_mode']),
            function (array $payload): MockResponse {
                $this->assertSame('permission_mode = default', MockAnthropicSse::lastToolResultText($payload));
                $this->assertStringNotContainsString('You are in plan mode', json_encode($payload['system']));
                return MockAnthropicSse::textResponse('done');
            },
        ], model: 'claude-sonnet-4-6');
        $result = HaoCode::query('plan', new HaoCodeConfig(
            cwd: $this->projectDir, permissionMode: 'bypass_permissions', maxBudgetUsd: 1.0,
            allowedTools: ['EnterPlanMode', 'ExitPlanMode', 'Write', 'Config'], planExitPolicy: 'auto',
        ));

        $this->assertSame('done', $result->text);
        $this->assertFileDoesNotExist($this->projectDir.'/blocked.txt');
    }

    public function test_human_approval_of_a_dynamically_entered_plan_can_start_implementation(): void
    {
        $this->bootWithMock([
            MockAnthropicSse::toolUseResponse('enter', 'EnterPlanMode', []),
            MockAnthropicSse::toolUseResponse('leave', 'ExitPlanMode', ['plan' => 'ship it']),
            function (array $payload): MockResponse {
                $this->assertStringContainsString('Approved plan', json_encode($payload['messages']));
                return MockAnthropicSse::toolUseResponse('check', 'Config', ['key' => 'permission_mode']);
            },
            function (array $payload): MockResponse {
                $this->assertSame('permission_mode = default', MockAnthropicSse::lastToolResultText($payload));
                return MockAnthropicSse::textResponse('implemented');
            },
        ]);
        $config = new HaoCodeConfig(
            cwd: $this->projectDir, allowedTools: ['EnterPlanMode', 'ExitPlanMode', 'Config'],
            ephemeral: false, hitlMode: 'auto',
        );
        try {
            HaoCode::query('plan', $config);
            $this->fail('Expected a plan approval.');
        } catch (HumanInterruptException $e) {
            $interrupt = $e->interrupt;
        }
        $result = HaoCode::resumeInterrupt(
            $interrupt->sessionId, $interrupt->id, [HumanDecision::approve('leave')], $config,
        );
        $this->assertSame('implemented', $result->text);
    }

    public function test_approved_plan_stays_approved_on_the_same_conversation(): void
    {
        $this->bootWithMock([
            MockAnthropicSse::toolUseResponse('leave', 'ExitPlanMode', ['plan' => 'ship it']),
            MockAnthropicSse::textResponse('ready'),
            MockAnthropicSse::toolUseResponse('check', 'Config', ['key' => 'permission_mode']),
            function (array $payload): MockResponse {
                $this->assertSame('permission_mode = default', MockAnthropicSse::lastToolResultText($payload));
                return MockAnthropicSse::textResponse('implemented');
            },
        ]);
        $conversation = HaoCode::conversation(new HaoCodeConfig(
            cwd: $this->projectDir, permissionMode: 'plan', allowedTools: ['ExitPlanMode', 'Config'],
            ephemeral: false,
        ));
        try {
            $conversation->send('plan');
            $this->fail('Expected a plan approval.');
        } catch (HumanInterruptException $e) {
            $conversation->resumeInterrupt($e->interrupt->id, [HumanDecision::approve('leave')]);
        }
        $this->assertSame('implemented', $conversation->send('continue')->text);
    }

    public function test_cancellation_after_reported_input_keeps_the_usage_in_the_total(): void
    {
        $model = 'claude-sonnet-4-6';
        $this->bootWithMock([MockAnthropicSse::textResponse('partial', model: $model)], model: $model);
        $abort = new AbortController();
        $result = HaoCode::query('cancel', new HaoCodeConfig(
            cwd: $this->projectDir, abortController: $abort,
            onText: fn () => $abort->abort(),
        ));
        $this->assertSame(RunTerminationReason::Cancelled, $result->terminationReason);
        $this->assertSame(32, $result->usage['input_tokens']);
        $this->assertGreaterThan(0, $result->cost);
    }

    public function test_a_broken_stream_callback_cannot_bypass_the_budget_on_the_next_send(): void
    {
        $model = 'claude-sonnet-4-6';
        $this->bootWithMock([MockAnthropicSse::textResponse('partial', model: $model)], model: $model);
        $conversation = HaoCode::conversation(new HaoCodeConfig(
            cwd: $this->projectDir, maxBudgetUsd: 0.000090,
            onText: static fn () => throw new \RuntimeException('client disconnected'),
        ));
        try {
            $conversation->send('start');
            $this->fail('Expected the text callback to fail.');
        } catch (\RuntimeException $e) {
            $this->assertSame('client disconnected', $e->getMessage());
        }
        $result = $conversation->send('continue');
        $this->assertSame(RunTerminationReason::BudgetExhausted, $result->terminationReason);
        $this->assertSame(32, $result->inputTokens());
        $this->assertSame([], $result->calls);
    }

    public function test_approved_skill_is_delivered_once_and_preserved_on_next_resume(): void
    {
        $this->bootWithMock([
            MockAnthropicSse::toolUseResponse('skill', 'Skill', ['skill' => 'demo']),
            function (array $payload): MockResponse {
                $this->assertSame('skill-model', $payload['model']);
                $this->assertSame(1, substr_count(json_encode($payload['messages']), 'BODY_354'));
                return MockAnthropicSse::textResponse('done');
            },
            function (array $payload): MockResponse {
                $this->assertSame('parent-model', $payload['model']);
                $this->assertSame(1, substr_count(json_encode($payload['messages']), 'BODY_354'));
                return MockAnthropicSse::textResponse('still present');
            },
        ], model: 'parent-model');
        $config = new HaoCodeConfig(
            cwd: $this->projectDir, allowedTools: ['Skill'], ephemeral: false,
            skills: [new SdkSkill('demo', 'test', 'BODY_354', model: 'skill-model')],
            interruptOn: ['Skill' => true], hitlMode: 'ask',
        );
        try {
            HaoCode::query('use demo', $config);
            $this->fail('Expected Skill review.');
        } catch (HumanInterruptException $e) {
            $interrupt = $e->interrupt;
        }
        HaoCode::resumeInterrupt($interrupt->sessionId, $interrupt->id, [HumanDecision::approve('skill')], $config);
        $conversation = HaoCode::resume($interrupt->sessionId, $config);
        try {
            $this->assertSame('still present', $conversation->send('again')->text);
        } finally {
            $conversation->close();
        }
    }

    public function test_tool_search_reveals_a_deferred_mcp_tool_on_the_next_request(): void
    {
        $this->bootWithMock([
            function (array $payload): MockResponse {
                $this->assertSame(['ToolSearch'], array_column($payload['tools'], 'name'));
                return MockAnthropicSse::toolUseResponse('search', 'ToolSearch', ['query' => 'probe7']);
            },
            function (array $payload): MockResponse {
                $tools = array_column($payload['tools'], 'name');
                $this->assertContains('mcp__probe7__echo_value', $tools);
                $this->assertNotContains('mcp__probe1__echo_value', $tools);
                return MockAnthropicSse::toolUseResponse('echo', 'mcp__probe7__echo_value', ['value' => 'ok']);
            },
            function (array $payload): MockResponse {
                $this->assertSame('echo: ok', MockAnthropicSse::lastToolResultText($payload));
                return MockAnthropicSse::textResponse('worked');
            },
        ]);
        $allowed = ['ToolSearch'];
        $servers = [];
        foreach (range(1, 8) as $index) {
            $servers['probe'.$index] = [
                'transport' => 'stdio', 'command' => PHP_BINARY,
                'args' => [dirname(__DIR__).'/fixtures/mcp-jsonl-probe-server.php'],
            ];
            $allowed[] = "mcp__probe{$index}__echo_value";
        }
        if (! is_dir($this->projectDir.'/.haocode')) {
            mkdir($this->projectDir.'/.haocode');
        }
        file_put_contents($this->projectDir.'/.haocode/settings.json', json_encode(['mcp_servers' => $servers]));
        $result = HaoCode::query('search', new HaoCodeConfig(cwd: $this->projectDir, allowedTools: $allowed, permissionMode: 'bypass_permissions'));
        $this->assertSame('worked', $result->text);
    }
}
