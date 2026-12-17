<?php

declare(strict_types=1);

namespace Tests\Unit;

use HaoCode\Services\Agent\GoalVerificationPolicy;
use PHPUnit\Framework\TestCase;

class GoalVerificationPolicyTest extends TestCase
{
    public function test_it_confronts_the_model_with_the_goal_and_its_answer(): void
    {
        $policy = new GoalVerificationPolicy('All tests pass on CI');

        $instruction = $policy->instruction('I updated the config.', 0);

        $this->assertStringContainsString(GoalVerificationPolicy::MARKER, $instruction);
        $this->assertStringContainsString('# Goal check', $instruction);
        $this->assertStringContainsString('All tests pass on CI', $instruction);
        $this->assertStringContainsString('I updated the config.', $instruction);
    }

    public function test_the_allowance_is_spent_after_the_configured_rounds(): void
    {
        $policy = new GoalVerificationPolicy('goal', 1);

        $this->assertNotNull($policy->instruction('answer', 0));
        $this->assertNull($policy->instruction('answer', 1));
    }

    public function test_more_rounds_can_be_allowed(): void
    {
        $policy = new GoalVerificationPolicy('goal', 2);

        $this->assertNotNull($policy->instruction('answer', 0));
        $this->assertNotNull($policy->instruction('answer', 1));
        $this->assertNull($policy->instruction('answer', 2));
    }

    public function test_zero_rounds_never_asks(): void
    {
        $this->assertNull((new GoalVerificationPolicy('goal', 0))->instruction('answer', 0));
    }

    public function test_a_long_answer_is_truncated(): void
    {
        $policy = new GoalVerificationPolicy('goal');

        $instruction = $policy->instruction(str_repeat('x', 9000), 0);

        $this->assertStringContainsString('(truncated)', $instruction);
        $this->assertLessThan(5000, mb_strlen($instruction));
    }

    public function test_progress_between_checks_resets_the_allowance(): void
    {
        $policy = new GoalVerificationPolicy('goal', 1);

        $this->assertNotNull($policy->review('I will edit the file next.', true));
        $policy->noteToolResults([['tool_use_id' => 'a', 'content' => 'ok', 'is_error' => false]]);
        $this->assertNotNull($policy->review('Edited; tests next.', true));
        $this->assertNull($policy->review('Same summary again.', true));
        $this->assertSame(2, $policy->snapshot()['rounds_used']);
        $this->assertSame('self_reviewed', $policy->snapshot()['status']);
    }

    public function test_failed_tool_results_are_not_progress(): void
    {
        $policy = new GoalVerificationPolicy('goal', 1);

        $this->assertNotNull($policy->review('draft', true));
        $policy->noteToolResults([['tool_use_id' => 'a', 'content' => 'boom', 'is_error' => true]]);
        $this->assertNull($policy->review('draft', true));
    }

    public function test_answer_only_reviews_and_host_verifiers_keep_a_fixed_allowance(): void
    {
        $ok = [['tool_use_id' => 'a', 'content' => 'ok', 'is_error' => false]];

        $answerOnly = new GoalVerificationPolicy('goal', 1);
        $this->assertNotNull($answerOnly->review('draft', false));
        $answerOnly->noteToolResults($ok);
        $this->assertNull($answerOnly->review('draft', false));

        $hosted = new GoalVerificationPolicy('goal', 1, static fn (): string => 'need proof');
        $this->assertNotNull($hosted->review('draft', true));
        $hosted->noteToolResults($ok);
        $this->assertNull($hosted->review('draft', true));
        $this->assertSame('unmet', $hosted->snapshot()['status']);
    }

    public function test_the_check_asks_the_model_to_keep_working_instead_of_summarizing(): void
    {
        $instruction = (new GoalVerificationPolicy('goal'))->instruction('Next I will run the tests.', 0);

        $this->assertStringContainsString('continue the work now by calling tools', $instruction);
        $this->assertStringContainsString('Do not describe next steps', $instruction);
    }
}
