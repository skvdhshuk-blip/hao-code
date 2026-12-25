#!/usr/bin/env php
<?php

use HaoCode\Sdk\HaoCode;
use HaoCode\Sdk\HaoCodeConfig;

if (!getenv('GEMINI_API_KEY')) {
    fwrite(STDERR, "[skip] 需要 GEMINI_API_KEY\n");
    exit(0);
}

require __DIR__.'/_bootstrap.php';

echo HaoCode::query('Explain a PHP generator in one sentence.', new HaoCodeConfig(
    providerType: 'gemini',
    model: 'gemini-2.5-flash',
    thinkingEnabled: false,
    maxTokens: 128,
    maxTurns: 1,
    allowedTools: [],
    contextPreset: 'generic',
))."\n";
