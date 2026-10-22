<?php

declare(strict_types=1);

namespace Tests\Unit;

use HaoCode\Services\Settings\ModelCatalog;
use Tests\TestCase;

class ModelCapabilitiesTest extends TestCase
{
    public function test_known_model_facts_are_resolved(): void
    {
        $capabilities = ModelCatalog::capabilitiesFor('openai_chat', 'gpt-4o-2024-08-06');

        $this->assertNotNull($capabilities);
        $this->assertSame(128_000, $capabilities->contextWindow);
        $this->assertSame(16_384, $capabilities->maxOutputTokens);
        $this->assertTrue($capabilities->supportsImages);
        $this->assertTrue($capabilities->supportsTools);
        $this->assertTrue($capabilities->supportsStrictTools);
    }

    public function test_the_longest_family_key_wins(): void
    {
        $capabilities = ModelCatalog::capabilitiesFor('openai', 'gpt-4o-mini-2024-07-18');

        $this->assertNotNull($capabilities);
        $this->assertSame(16_384, $capabilities->maxOutputTokens);
    }

    public function test_unknown_dated_family_models_keep_family_limits(): void
    {
        $capabilities = ModelCatalog::capabilitiesFor('anthropic', 'claude-sonnet-9-20300101');

        $this->assertNotNull($capabilities);
        $this->assertSame(200_000, $capabilities->contextWindow);
        $this->assertSame('family', $capabilities->source);
    }

    public function test_unknown_models_have_no_facts(): void
    {
        $this->assertNull(ModelCatalog::capabilitiesFor('anthropic', 'acme-private-model'));
    }
}
