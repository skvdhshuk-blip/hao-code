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
}
