<?php

declare(strict_types=1);

use HaoAgent\Core\Agent;
use HaoAgent\Core\Bridge\HaoAiModel;
use HaoAgent\Core\Tool;
use HaoAi\Client;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

require dirname(__DIR__, 2).'/vendor/autoload.php';

// The two model replies come from local fixtures. No SDK runtime or credentials are required.
$http = new MockHttpClient(static function (string $method, string $url, array $options): MockResponse {
    $request = json_decode($options['body'], true, 512, JSON_THROW_ON_ERROR);
    $last = end($request['messages']);
    if ($last['role'] === 'tool') {
        $delta = ['content' => 'Order 42 is '.$last['content'].'.'];
        $finish = 'stop';
    } else {
        $delta = ['tool_calls' => [[
            'index' => 0, 'id' => 'lookup-42', 'type' => 'function',
            'function' => ['name' => 'order_status', 'arguments' => '{"id":42}'],
        ]]];
        $finish = 'tool_calls';
    }
    $chunk = ['choices' => [['delta' => $delta, 'finish_reason' => $finish]]];

    return new MockResponse(['data: '.json_encode($chunk, JSON_THROW_ON_ERROR)."\n\ndata: [DONE]\n\n"]);
});

$agent = new Agent(
    model: new HaoAiModel(new Client('openai_chat', 'offline', 'demo-only', httpClient: $http)),
    tools: [Tool::make(
        name: 'order_status',
        description: 'Find the status of one order',
        schema: ['type' => 'object', 'properties' => ['id' => ['type' => 'integer']], 'required' => ['id']],
        handler: static fn (array $input): string => ($input['id'] ?? null) === 42 ? 'shipped' : 'unknown',
    )],
    maxTurns: 2,
);

$result = $agent->run('Where is order 42?');
echo $result->text, PHP_EOL;
