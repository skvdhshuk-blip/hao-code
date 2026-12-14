#!/usr/bin/env php
<?php

use HaoCode\Sdk\HaoCode;
use HaoCode\Sdk\HaoCodeConfig;

if (!getenv('DEEPSEEK_API_KEY')) {
    fwrite(STDERR, "[skip] 需要 DEEPSEEK_API_KEY\n");
    exit(0);
}

require __DIR__.'/_bootstrap.php';

echo HaoCode::query('Explain a PHP generator in one sentence.', new HaoCodeConfig(
    providerType: 'deepseek',
    thinkingEnabled: false,
    maxTokens: 128,
    maxTurns: 1,
    allowedTools: [],
    contextPreset: 'generic',
))."\n";
