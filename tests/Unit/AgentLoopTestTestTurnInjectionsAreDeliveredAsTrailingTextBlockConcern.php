<?php

namespace Tests\Unit;

use HaoCode\Services\Agent\QueryEngine;
use HaoCode\Services\Agent\StreamProcessor;
use HaoCode\Tools\ToolResult;

trait AgentLoopTestTestTurnInjectionsAreDeliveredAsTrailingTextBlockConcern
{
    public function test_turn_injections_are_delivered_as_a_trailing_text_block(): void
    {
        $queryEngine = $this->createMock(QueryEngine::class);
        $tool = $this->makeTool('noop', fn (): ToolResult => ToolResult::success('tool ran'));
        $loop = $this->makeEarlyExecutionLoop($queryEngine, $tool);

        $producerCalls = [];
        $loop->turnInjections()->addProducer(
            function (int $turn, string $session) use (&$producerCalls): ?string {
                $producerCalls[] = [$turn, $session];

                return $turn === 1 ? '# Background task updates' : null;
            },
        );

        $queryCount = 0;
        $secondRequestMessages = [];
        $queryEngine->expects($this->exactly(2))
            ->method('query')
            ->willReturnCallback(
                function (...$args) use (&$queryCount, &$secondRequestMessages): StreamProcessor {
                    $queryCount++;
                    if ($queryCount === 1) {
                        return $this->makeValidToolUseProcessor('noop', 'toolu_inject', []);
                    }
                    $secondRequestMessages = $args[1];

                    return $this->makePlainTextProcessor('all done');
                },
            );

        $this->assertSame('all done', $loop->run('do the thing'));

        // Consulted at run start (turn 0, so work finished between sends is delivered)
        // and again after each completed tool turn, with that turn's number.
        $this->assertSame([[0, 'test-session'], [1, 'test-session']], $producerCalls);

        $lastMessage = end($secondRequestMessages);
        $this->assertSame('user', $lastMessage['role']);
        $blocks = $lastMessage['content'];
        $this->assertSame('tool_result', $blocks[0]['type']);

        // The injected text is a trailing block, after every tool_result.
        $trailing = end($blocks);
        $this->assertSame('text', $trailing['type']);
        $this->assertSame('# Background task updates', $trailing['text']);
    }

    public function test_turn_injections_queued_before_a_run_ride_on_the_user_message(): void
    {
        $queryEngine = $this->createMock(QueryEngine::class);
        $tool = $this->makeTool('noop', fn (): ToolResult => ToolResult::success('tool ran'));
        $loop = $this->makeEarlyExecutionLoop($queryEngine, $tool);

        // A background task that finished between two send() calls.
        $loop->turnInjections()->push('# Background task updates');

        $firstRequestMessages = [];
        $queryEngine->expects($this->once())
            ->method('query')
            ->willReturnCallback(
                function (...$args) use (&$firstRequestMessages): StreamProcessor {
                    $firstRequestMessages = $args[1];

                    return $this->makePlainTextProcessor('acknowledged');
                },
            );

        $this->assertSame('acknowledged', $loop->run('next question'));

        $blocks = $firstRequestMessages[0]['content'];
        $trailing = end($blocks);
        $this->assertSame('text', $trailing['type']);
        $this->assertSame('# Background task updates', $trailing['text']);
    }

    public function test_a_tool_can_terminate_the_run_after_its_batch_is_recorded(): void
    {
        $queryEngine = $this->createMock(QueryEngine::class);
        $tool = $this->makeTool('handoff', function (array $input, $context): ToolResult {
            $context->turnInjections?->requestTermination('plan_ready', 'THE PLAN');

            return ToolResult::success('handed off');
        });
        $loop = $this->makeEarlyExecutionLoop($queryEngine, $tool);

        $queryEngine->expects($this->once())
            ->method('query')
            ->willReturn($this->makeValidToolUseProcessor('handoff', 'toolu_handoff', []));

        $outcome = $loop->runOutcome('design something');

        $this->assertSame('THE PLAN', $outcome->text);
        $this->assertSame(
            \HaoCode\Contracts\RunTerminationReason::PlanReady,
            $outcome->terminationReason,
        );
    }

    public function test_a_steer_during_a_tool_is_its_own_user_message_after_the_tool_result(): void
    {
        $queryEngine = $this->createMock(QueryEngine::class);
        $loop = null;
        $tool = $this->makeTool('noop', function () use (&$loop): ToolResult {
            $loop->runSteer()->steer('make it blue');

            return ToolResult::success('tool ran');
        });
        $loop = $this->makeEarlyExecutionLoop($queryEngine, $tool);

        $followUp = [];
        $queryCount = 0;
        $queryEngine->expects($this->exactly(2))
            ->method('query')
            ->willReturnCallback(
                function (...$args) use (&$queryCount, &$followUp): StreamProcessor {
                    $queryCount++;
                    if ($queryCount === 1) {
                        return $this->makeValidToolUseProcessor('noop', 'toolu_steer', []);
                    }
                    $followUp = $args[1];

                    return $this->makePlainTextProcessor('recolored');
                },
            );

        $this->assertSame('recolored', $loop->run('paint it'));

        $toolMessage = $followUp[count($followUp) - 2];
        $steerMessage = $followUp[count($followUp) - 1];
        $this->assertSame('user', $toolMessage['role']);
        $this->assertSame('tool_result', $toolMessage['content'][0]['type']);
        $this->assertStringNotContainsString('make it blue', json_encode($toolMessage));
        $this->assertSame('user', $steerMessage['role']);
        $this->assertStringContainsString('make it blue', json_encode($steerMessage));
    }

    public function test_a_queued_message_waits_until_the_model_would_stop(): void
    {
        $queryEngine = $this->createMock(QueryEngine::class);
        $loop = null;
        $tool = $this->makeTool('noop', function () use (&$loop): ToolResult {
            $loop->runSteer()->queue('after you finish');

            return ToolResult::success('tool ran');
        });
        $loop = $this->makeEarlyExecutionLoop($queryEngine, $tool);

        $second = [];
        $third = [];
        $queryCount = 0;
        $queryEngine->expects($this->exactly(3))
            ->method('query')
            ->willReturnCallback(
                function (...$args) use (&$queryCount, &$second, &$third): StreamProcessor {
                    $queryCount++;
                    if ($queryCount === 1) {
                        return $this->makeValidToolUseProcessor('noop', 'toolu_queue', []);
                    }
                    if ($queryCount === 2) {
                        $second = $args[1];

                        return $this->makePlainTextProcessor('done for now');
                    }
                    $third = $args[1];

                    return $this->makePlainTextProcessor('followed up');
                },
            );

        $this->assertSame('followed up', $loop->run('start'));
        $this->assertStringNotContainsString('after you finish', json_encode($second));
        $this->assertStringContainsString('after you finish', json_encode($third));
    }

    public function test_a_steer_during_the_model_stream_is_not_replayed_as_the_partial_reply(): void
    {
        $queryEngine = $this->createMock(QueryEngine::class);
        $tool = $this->makeTool('noop', fn (): ToolResult => ToolResult::success('unused'));
        $loop = $this->makeEarlyExecutionLoop($queryEngine, $tool);

        $second = [];
        $queryCount = 0;
        $queryEngine->expects($this->exactly(2))
            ->method('query')
            ->willReturnCallback(
                function (...$args) use (&$queryCount, &$second, $loop): StreamProcessor {
                    $queryCount++;
                    if ($queryCount === 1) {
                        $loop->runSteer()->steer('stop, do this instead');

                        return $this->makePlainTextProcessor('partial answer that must not be replayed');
                    }
                    $second = $args[1];

                    return $this->makePlainTextProcessor('did the new thing');
                },
            );

        $this->assertSame('did the new thing', $loop->run('paint it'));
        $encoded = json_encode($second);
        $this->assertStringContainsString('stop, do this instead', $encoded);
        $this->assertStringNotContainsString('partial answer that must not be replayed', $encoded);
    }
}
