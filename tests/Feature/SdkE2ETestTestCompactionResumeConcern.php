<?php

declare(strict_types=1);

namespace Tests\Feature;

use HaoCode\Sdk\HaoCode;
use HaoCode\Sdk\HaoCodeConfig;
use HaoCode\Services\Session\SessionManager;
use Symfony\Component\HttpClient\Response\MockResponse;
use Tests\Support\MockAnthropicSse;

trait SdkE2ETestTestCompactionResumeConcern
{
    public function test_resume_restores_persistent_user_text_after_a_tool_turn(): void
    {
        $manager = new SessionManager(true, $this->sessionDir);
        $manager->recordUserMessage('run the skill');
        $manager->recordTurn(
            ['role' => 'assistant', 'content' => [[
                'type' => 'tool_use',
                'id' => 'toolu_skill',
                'name' => 'Skill',
                'input' => ['skill' => 'review'],
            ]]],
            [['tool_use_id' => 'toolu_skill', 'content' => 'Launching skill: /review', 'is_error' => false]],
            'SKILL BODY AS USER TEXT',
        );

        $this->bootWithMock([
            function (array $payload): MockResponse {
                $encoded = json_encode($payload['messages'] ?? []);
                $this->assertIsString($encoded);
                $this->assertStringContainsString('SKILL BODY AS USER TEXT', $encoded);

                return MockAnthropicSse::textResponse('continued');
            },
        ]);

        $conversation = HaoCode::resume($manager->getSessionId(), new HaoCodeConfig(
            cwd: $this->projectDir,
            allowedTools: [],
            ephemeral: false,
            allowCwdOverride: true,
        ));
        try {
            $result = $conversation->send('continue');
        } finally {
            $conversation->close();
        }

        $this->assertSame('continued', $result->text);
    }

    public function test_resume_starts_from_the_persisted_compaction_boundary(): void
    {
        $manager = new SessionManager(true, $this->sessionDir);
        $manager->recordUserMessage('old question');
        $manager->recordTurn(['role' => 'assistant', 'content' => 'old answer'], []);
        $manager->recordUserMessage('recent question');
        $manager->recordTurn(['role' => 'assistant', 'content' => 'recent answer'], []);
        $manager->recordCompaction(
            [
                ['role' => 'user', 'content' => '[compaction summary]'],
                ['role' => 'assistant', 'content' => '[Acknowledged. Continuing from where we left off.]'],
            ],
            1,
            3,
        );

        $this->bootWithMock([
            function (array $payload): MockResponse {
                $messages = $payload['messages'] ?? [];
                $this->assertCount(4, $messages);
                $this->assertStringContainsString(
                    '[compaction summary]',
                    (string) ($messages[0]['content'] ?? ''),
                );
                $this->assertStringNotContainsString('old question', json_encode($messages));
                $this->assertSame('new question', MockAnthropicSse::lastUserText($payload));

                return MockAnthropicSse::textResponse('resumed after compaction');
            },
        ]);

        $conversation = HaoCode::resume($manager->getSessionId(), new HaoCodeConfig(
            cwd: $this->projectDir,
            allowedTools: [],
            ephemeral: false,
            allowCwdOverride: true,
        ));
        try {
            $result = $conversation->send('new question');
        } finally {
            $conversation->close();
        }

        $this->assertSame('resumed after compaction', $result->text);
    }
}
