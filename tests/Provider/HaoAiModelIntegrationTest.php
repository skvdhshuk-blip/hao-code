<?php

declare(strict_types=1);

namespace Tests\Provider;

use HaoAgent\Core\Agent;
use HaoAgent\Core\Bridge\HaoAiModel;
use HaoAgent\Core\Tool;
use HaoAi\Client;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/** Exercise the optional bridge with both packages installed and no SDK runtime. */
final class HaoAiModelIntegrationTest extends TestCase
{
    public static function protocols(): iterable
    {
        yield ['anthropic', 'anthropic'];
        yield ['openai', 'openai-responses'];
        yield ['openai_chat', 'openai-chat'];
        yield ['gemini', 'gemini'];
    }

    #[DataProvider('protocols')]
    public function test_model_round_trips_the_tool_id_and_result_on_the_wire(string $provider, string $fixture): void
    {
        $requests = [];
        $http = new MockHttpClient(static function ($method, $url, $options) use (&$requests, $fixture) {
            $requests[] = json_decode($options['body'], true, 512, JSON_THROW_ON_ERROR);
            $turn = count($requests);
            $path = __DIR__."/../fixtures/provider-matrix/sse/{$fixture}-multi-turn-tool-turn{$turn}.sse";

            return new MockResponse([file_get_contents($path)]);
        });
        $agent = new Agent(
            model: new HaoAiModel(new Client($provider, 'fixture', 'test', httpClient: $http)),
            systemPrompt: 'Only use the clock tool.',
            tools: [Tool::make(
                name: 'get_time',
                description: 'Look up a time',
                schema: ['type' => 'object', 'properties' => ['timezone' => ['type' => 'string']]],
                handler: static fn (array $input): string => 'clock for '.$input['timezone'],
            )],
            maxTurns: 2,
        );

        $stream = $agent->stream('What time is it in Tokyo?');
        $events = iterator_to_array($stream);
        self::assertSame('It is currently 10:00 AM in Tokyo.', $stream->getReturn()->text);
        self::assertCount(2, $requests);
        self::assertSame(['tool_start', 'tool_end'], array_values(array_intersect(
            array_column($events, 'type'), ['tool_start', 'tool_end'],
        )));
        $history = $requests[1]['messages'] ?? $requests[1]['input'] ?? $requests[1]['contents'];
        $last = end($history);
        [$id, $text] = match ($provider) {
            'anthropic' => [$last['content'][0]['tool_use_id'], $last['content'][0]['content']],
            'openai' => [$last['call_id'], $last['output']],
            'openai_chat' => [$last['tool_call_id'], $last['content']],
            'gemini' => [$last['parts'][0]['functionResponse']['id'], $last['parts'][0]['functionResponse']['response']['result']],
        };
        self::assertSame('toolu_mt01', $id);
        self::assertSame('clock for Asia/Tokyo', $text);
    }
}
