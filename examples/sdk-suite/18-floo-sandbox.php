<?php

declare(strict_types=1);

use HaoCode\Sdk\Sandbox\Backends\FlooSandboxBackend;
use HaoCode\Sdk\Sandbox\SandboxConfig;

if (! getenv('FLOO_API_KEY') && ! getenv('FLOO_KEY')) {
    fwrite(STDERR, "[skip] Set FLOO_API_KEY to run the live Floo demo.\n");
    exit(0);
}
require __DIR__.'/_bootstrap.php';

// This creates a billable sandbox. Only the sample text goes to Floo.
$sandbox = new FlooSandboxBackend(SandboxConfig::floo(
    mode: 'full',
    lifetimeSeconds: 300,
    timeoutSeconds: 180,
));
try {
    $path = '/workspace/hello.txt';
    $sandbox->writeFile($path, "Hello from PHP\n");
    $result = $sandbox->exec('cat hello.txt');
    if ($result['exitCode'] !== 0 || $result['stdout'] !== $sandbox->readFile($path)) {
        throw new RuntimeException('Floo file round trip failed. '.$result['stderr']);
    }
    echo $result['stdout'];
} finally {
    $sandbox->close();
}
