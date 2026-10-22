<?php

declare(strict_types=1);

namespace Tests\Feature;

use HaoCode\Sdk\HaoCode;
use HaoCode\Sdk\HaoCodeConfig;

trait SdkE2ETestTestImageGateConcern
{
    public function test_images_are_refused_before_a_request_for_a_text_only_model(): void
    {
        $this->bootWithMock([]);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('does not accept image input');

        HaoCode::query('Describe this picture.', new HaoCodeConfig(
            providerType: 'openai_chat',
            model: 'deepseek-chat',
            apiKey: 'test-key',
            baseUrl: 'https://mock.openai.test',
            allowedTools: [],
            images: [
                'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==',
            ],
        ));
    }
}
