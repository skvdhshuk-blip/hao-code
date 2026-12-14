<?php

declare(strict_types=1);

use HaoCode\Contracts\RunTerminationReason;
use HaoCode\Sdk\HaoCode;
use HaoCode\Sdk\HaoCodeConfig;

// A single local consumer and any number of producers. Keep the database private.
$command = $argv[1] ?? '';
$path = getenv('HAOCODE_QUEUE_DB');
if (! $path || $command === '') {
    fwrite(STDERR, "[skip] Set HAOCODE_QUEUE_DB and pass enqueue, work, once, or status <id>.\n");
    exit(0);
}
if (! in_array($command, ['enqueue', 'work', 'once', 'status'], true) || $path === ':memory:') {
    throw new InvalidArgumentException('Use a local database file and enqueue, work, once, or status <id>.');
}
umask(0077);
$db = new PDO('sqlite:'.$path);
$db->exec('PRAGMA busy_timeout = 5000');
$db->exec('CREATE TABLE IF NOT EXISTS agent_jobs (
    id INTEGER PRIMARY KEY, prompt TEXT NOT NULL, status TEXT NOT NULL,
    answer TEXT, reason TEXT
)');

if ($command === 'enqueue') {
    $prompt = trim(stream_get_contents(STDIN));
    if ($prompt === '') {
        throw new InvalidArgumentException('Provide a prompt on standard input.');
    }
    $db->prepare("INSERT INTO agent_jobs (prompt, status) VALUES (?, 'queued')")->execute([$prompt]);
    echo $db->lastInsertId().PHP_EOL;
    exit(0);
}
if ($command === 'status') {
    $read = $db->prepare('SELECT id, status, answer, reason FROM agent_jobs WHERE id = ?');
    $read->execute([$argv[2] ?? null]);
    $job = $read->fetch(PDO::FETCH_ASSOC);
    if (! $job) {
        throw new InvalidArgumentException('Unknown job ID.');
    }
    echo json_encode($job, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE).PHP_EOL;
    exit(0);
}

if (! getenv('ANTHROPIC_API_KEY')) {
    throw new RuntimeException('Set ANTHROPIC_API_KEY before starting a worker.');
}
require __DIR__.'/_bootstrap.php';

// Hold this lock for the lifetime of the consumer. Never hold a database
// transaction open during a model call. Producers can keep submitting jobs.
$lock = fopen(realpath($path).'.worker.lock', 'c');
if (! $lock || ! flock($lock, LOCK_EX | LOCK_NB)) {
    fwrite(STDERR, "Another worker owns this queue.\n");
    exit(75);
}
$db->exec("UPDATE agent_jobs SET status = 'unknown', reason = 'worker_lost' WHERE status = 'running'");
$claim = $db->prepare("UPDATE agent_jobs SET status = 'running' WHERE id = ? AND status = 'queued'");
$finish = $db->prepare("UPDATE agent_jobs SET status = ?, answer = ?, reason = ? WHERE id = ? AND status = 'running'");
$config = new HaoCodeConfig(allowedTools: [], contextPreset: 'generic');

do {
    $job = $db->query("SELECT id, prompt FROM agent_jobs WHERE status = 'queued' ORDER BY id LIMIT 1")
        ->fetch(PDO::FETCH_ASSOC);
    if (! $job) {
        if ($command === 'once') {
            break;
        }
        usleep(250_000);
        continue;
    }
    $claim->execute([$job['id']]);
    if ($claim->rowCount() !== 1) {
        continue;
    }
    try {
        $result = HaoCode::query($job['prompt'], $config);
        $status = $result->terminationReason === RunTerminationReason::Normal ? 'completed' : 'failed';
        $finish->execute([$status, $result->text, $result->terminationReason->value, $job['id']]);
    } catch (Throwable $e) {
        // An exception can occur after an external request was accepted.
        $finish->execute(['unknown', null, $e::class, $job['id']]);
        fwrite(STDERR, "Job {$job['id']} needs review.\n");
    }
} while ($command === 'work');
