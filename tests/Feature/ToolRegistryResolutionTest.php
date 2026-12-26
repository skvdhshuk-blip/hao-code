<?php

namespace Tests\Feature;

use HaoCode\Sdk\Sandbox\SandboxRuntime;
use HaoCode\Sdk\Sandbox\SandboxToolPolicy;
use HaoCode\Tools\ToolRegistry;
use Tests\TestCase;

class ToolRegistryResolutionTest extends TestCase
{
    public function test_the_tool_registry_can_be_resolved_from_the_container(): void
    {
        $registry = $this->app->make(ToolRegistry::class);

        $this->assertInstanceOf(ToolRegistry::class, $registry);
        $this->assertNotNull($registry->getTool('Agent'));
        $this->assertNotNull($registry->getTool('SendMessage'));
        $this->assertNull(
            $registry->getTool('CronCreate'),
            'Cron tools must not be advertised until a production execution driver is wired.',
        );
        $this->assertNull($registry->getTool('CronDelete'));
        $this->assertNull($registry->getTool('CronList'));
    }

    public function test_every_registered_builtin_has_an_explicit_sandbox_policy(): void
    {
        $tools = $this->app->make(ToolRegistry::class)->getAllTools();
        $policies = SandboxToolPolicy::builtins();
        $this->assertSame(
            array_keys($policies),
            array_keys($tools),
            'Register built-ins through SandboxToolPolicy::builtins() as shared, hostOnly or replace.',
        );

        $this->assertEqualsCanonicalizing(
            SandboxRuntime::RESERVED_TOOL_NAMES,
            array_filter(array_keys($tools), SandboxToolPolicy::isReplacement(...)),
            'Use replace() for exactly the tools reserved by SandboxRuntime::RESERVED_TOOL_NAMES.',
        );
    }
}
