<?php

namespace HaoCode\Services\Api;

/** Bind the shared protocol adapter to the SDK's run-scoped settings contract. */
class OpenAiChatProvider extends \HaoAi\Provider\OpenAiChatProvider implements SettingsAwareProvider
{
    protected function debugEnabled(): bool
    {
        return getenv('HAOCODE_STREAM_DEBUG') === '1';
    }
}
