<?php

declare(strict_types=1);

namespace Tests\Unit;

use HaoCode\Scripts\PhpAggregateSizeCheck;
use HaoCode\Scripts\RuntimeDependencyCheck;
use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 2).'/scripts/php-aggregate-size-check.php';
require_once dirname(__DIR__, 2).'/scripts/runtime-dependency-check.php';

final class ArchitectureGateTest extends TestCase
{
    public function test_production_aggregates_stay_within_trait_and_concern_limits(): void
    {
        $result = PhpAggregateSizeCheck::audit(dirname(__DIR__, 2));

        $this->assertGreaterThan(0, $result['classes']);
        $this->assertSame([], $result['issues']);
    }

    public function test_agent_runtime_files_are_named_by_domain_not_line_count(): void
    {
        $root = dirname(__DIR__, 2);
        $concerns = [];
        foreach ([$root.'/app/Services/Agent', $root.'/app/Services/Compact'] as $directory) {
            $files = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS),
            );
            foreach ($files as $file) {
                if ($file->isFile() && str_ends_with($file->getFilename(), 'Concern.php')) {
                    $concerns[] = ltrim(str_replace($root, '', $file->getPathname()), '/');
                }
            }
        }
        sort($concerns);

        $this->assertSame([], $concerns);
    }

    public function test_lower_layers_do_not_reach_into_the_sdk_runtime(): void
    {
        $this->assertSame([], RuntimeDependencyCheck::audit(dirname(__DIR__, 2)));
    }

    public function test_dependency_check_resolves_aliases_and_reports_the_call_site_with_a_fix(): void
    {
        $checker = new RuntimeDependencyCheck;
        foreach ([
            ['Tools', 'use HaoCode\Sdk\HaoCode as SDK;', 'SDK::query("demo");', 'Inject'],
            ['Services/Agent', '', '\HaoCode\Sdk\HaoCode::query("demo");', 'Inject'],
            ['Services/Run', 'use HaoCode\Support\Runtime\{SdkRuntime as R};', 'R::app();', 'Inject'],
            ['Tools', 'use function storage_path as path;', 'path();', 'storage path'],
            ['Services/Run', '', '\config("demo");', 'settings'],
            ['Services/Agent', '', 'app();', 'service'],
            ['Tools', 'use HaoCode\Services\Agent\{AgentLoop as Loop};', 'new Loop();', 'ToolUseContext'],
            ['Services/Run', '', 'function save(\HaoCode\Services\Agent\AgentLoop $loop) {}', 'run data'],
            ['Services/Agent', 'use HaoAi\Provider\GeminiProvider as Model;', 'new Model();', 'LlmProvider'],
            ['Services/Agent', 'use haocode\Services\Api\GeminiProvider as Model;', 'Model::class;', 'LlmProvider'],
            ['Services/Agent', '', '\HaoCode\Services\Api\OpenAiChatProvider::class;', 'LlmProvider'],
        ] as [$directory, $imports, $code, $hint]) {
            $path = "app/{$directory}/Example.php";
            $issues = $checker->scan("<?php namespace Example;\n{$imports}\n{$code}", $path);
            $this->assertCount(1, $issues, $code);
            $this->assertStringStartsWith("{$path}:3 ", $issues[0]);
            $this->assertStringContainsString($hint, $issues[0]);
        }
    }

    public function test_dependency_check_distinguishes_local_functions_from_global_fallback(): void
    {
        $source = <<<'PHP'
            <?php
            namespace Example;
            config();
            function config() {}
            \config();
            namespace Other;
            config();
            PHP;

        $issues = (new RuntimeDependencyCheck)->scan($source, 'app/Tools/Example.php');
        $this->assertCount(2, $issues);
        $this->assertStringContainsString(':5 calls global config()', $issues[0]);
        $this->assertStringContainsString(':7 calls global config()', $issues[1]);
    }

    public function test_dependency_check_permits_injected_contracts_and_unrelated_names(): void
    {
        $source = <<<'PHP'
            <?php
            namespace Example;
            use HaoCode\Services\Agent\AgentLoopFactory;
            use HaoAi\Provider\LlmProvider;
            use Example\Other as HaoCode;
            use function Example\config;
            function run(AgentLoopFactory $factory, LlmProvider $provider) {
                $provider->config();
                HaoCode::app();
                config('storage_path()');
            }
            PHP;

        $checker = new RuntimeDependencyCheck;
        $this->assertSame([], $checker->scan($source, 'app/Tools/Example.php'));
        $this->assertSame([], $checker->scan($source, 'app/Services/Agent/Example.php'));
    }
}
