<?php

namespace HaoCode\Sdk\Sandbox\Backends;

use HaoCode\Sdk\Sandbox\Floo\FlooClient;
use HaoCode\Sdk\Sandbox\SandboxBackendInterface;
use HaoCode\Sdk\Sandbox\SandboxConfig;
use HaoCode\Sdk\Sandbox\SandboxSearchMetadata;

/**
 * Floo-backed remote sandbox (https://getfloo.com/sandboxes).
 *
 * File reads and writes go through the Floo file API, which answers from
 * the sandbox workspace without a machine. Stat, list, delete, glob and
 * grep run as bounded shell commands through the exec API, the same way
 * the AgentRun backend implements glob and grep, because the file API
 * exposes content only. Like AgentRun, this backend is not revision-aware:
 * SandboxWriteTool rechecks the remote bytes before writing and reports
 * writeSafety=recheck_only.
 *
 * @api
 */
final class FlooSandboxBackend implements SandboxBackendInterface
{
    private const MAX_EXEC_OUTPUT_BYTES = 100_000;
    private const MAX_SEARCH_RESULTS = 100;
    private const IGNORED_DIRECTORY_NAMES = ['.git', '.hg', '.svn', 'node_modules', 'vendor'];

    private FlooClient $client;
    private bool $detached = false;

    public function __construct(private readonly SandboxConfig $config, ?FlooClient $client = null)
    {
        $this->client = $client ?? FlooClient::fromOptions($config->options);
    }

    public function stat(string $path): array
    {
        $quoted = escapeshellarg($path);
        $result = $this->exec(
            "if [ -f {$quoted} ]; then printf 'file %s %s' \"\$(stat -c %s {$quoted})\" \"\$(stat -c %Y {$quoted})\";"
            ." elif [ -d {$quoted} ]; then printf 'dir 0 %s' \"\$(stat -c %Y {$quoted})\";"
            ." elif [ -e {$quoted} ]; then printf 'other 0 0';"
            ." else printf 'missing'; fi",
            '/',
            30000,
        );
        if ($result['exitCode'] !== 0) {
            throw new \RuntimeException('Floo stat failed: '.trim($result['stderr']));
        }

        [$type, $size, $mtime] = array_pad(explode(' ', trim($result['stdout'])), 3, '0');
        if ($type === 'missing') {
            return ['exists' => false];
        }

        return [
            'exists' => true,
            'isFile' => $type === 'file',
            'isDir' => $type === 'dir',
            'size' => (int) $size,
            'mtime' => (int) $mtime,
        ];
    }

    public function readFile(string $path): string
    {
        return $this->client->readFile($path);
    }

    public function writeFile(string $path, string $content): void
    {
        $this->client->writeFile($path, $content);
    }

    public function delete(string $path): void
    {
        if (rtrim($path, '/') === '') {
            throw new \InvalidArgumentException('Refusing to delete the sandbox filesystem root.');
        }
        $result = $this->exec('rm -rf -- '.escapeshellarg($path), '/', 30000);
        if ($result['exitCode'] !== 0) {
            throw new \RuntimeException('Floo delete failed: '.trim($result['stderr']));
        }
    }

    public function list(string $path): array
    {
        $result = $this->exec(
            'find '.escapeshellarg($path).' -mindepth 1 -maxdepth 1 -print',
            '/',
            30000,
        );
        if ($result['exitCode'] !== 0) {
            throw new \RuntimeException('Floo list failed: '.trim($result['stderr']));
        }
        $paths = array_values(array_filter(
            array_map('trim', explode("\n", $result['stdout'])),
            static fn (string $line): bool => $line !== '',
        ));
        sort($paths, SORT_STRING);

        return $paths;
    }

    public function glob(string $pattern, ?string $path = null): array
    {
        SandboxSearchMetadata::begin($this);
        $cwd = $path ?? $this->config->remoteCwd;
        $result = $this->exec($this->buildPrunedFindCommand($cwd), '/', 30000);
        $matches = [];
        foreach (explode("\n", $result['stdout']) as $line) {
            $line = trim($line);
            if ($line !== '' && $this->matchesSearchPath($line, $cwd, $pattern)) {
                $matches[] = $line;
            }
        }
        $outputLimited = (bool) ($result['outputLimited'] ?? false);
        $resultLimited = count($matches) > self::MAX_SEARCH_RESULTS;
        $matches = array_values(array_unique(array_slice($matches, 0, self::MAX_SEARCH_RESULTS)));
        $this->recordSearchMetadata('glob', $resultLimited, $outputLimited, self::MAX_SEARCH_RESULTS);

        if ($result['exitCode'] !== 0 && $matches === [] && ! $resultLimited && ! $outputLimited) {
            if (trim($result['stderr']) !== '') {
                throw new \RuntimeException('Floo glob failed: '.trim($result['stderr']));
            }

            return [];
        }

        return $matches;
    }

    public function grep(string $pattern, ?string $path = null, ?string $glob = null, bool $caseInsensitive = false, int $limit = 250): array
    {
        SandboxSearchMetadata::begin($this);
        $cwd = $path ?? $this->config->remoteCwd;
        $limit = max(0, min($limit, 1000));
        if ($limit === 0) {
            $this->recordSearchMetadata('grep', true, false, 0);

            return [];
        }

        $cmd = $this->buildPrunedFindCommand($cwd, true)
            .' | xargs -0 grep -I -nH'.($caseInsensitive ? ' -i' : '')
            .' -- '.escapeshellarg($pattern)
            .' | head -n '.($limit + 1);
        $result = $this->exec($cmd, '/', 30000);
        $lines = array_values(array_filter(
            explode("\n", $result['stdout']),
            static fn (string $line): bool => trim($line) !== '',
        ));
        $outputLimited = (bool) ($result['outputLimited'] ?? false);
        $resultLimited = count($lines) > $limit;
        $lines = array_slice($lines, 0, $limit);
        $matches = [];
        foreach ($lines as $line) {
            [$file, $lineNo, $text] = array_pad(explode(':', $line, 3), 3, '');
            if ($glob !== null && $glob !== '' && ! $this->matchesSearchPath($file, $cwd, $glob)) {
                continue;
            }
            $matches[] = ['file' => $file, 'line' => (int) $lineNo, 'text' => $text];
        }
        $this->recordSearchMetadata('grep', $resultLimited, $outputLimited, $limit);

        if ($result['exitCode'] !== 0 && $matches === [] && ! $resultLimited && ! $outputLimited) {
            if (trim($result['stderr']) !== '') {
                throw new \RuntimeException('Floo grep failed: '.trim($result['stderr']));
            }

            return [];
        }

        return $matches;
    }

    public function exec(string $command, ?string $cwd = null, int $timeoutMs = 120000, ?callable $shouldAbort = null): array
    {
        if ($shouldAbort !== null && $shouldAbort()) {
            return ['stdout' => '', 'stderr' => '', 'exitCode' => 130, 'timedOut' => false, 'aborted' => true, 'outputLimited' => false];
        }

        $result = $this->client->exec(
            $command,
            $cwd ?? $this->config->remoteCwd,
            max(1, (int) ceil($timeoutMs / 1000)),
            $shouldAbort,
        );
        if (($result['__haocode_aborted'] ?? false) === true) {
            return ['stdout' => '', 'stderr' => '', 'exitCode' => 130, 'timedOut' => false, 'aborted' => true, 'outputLimited' => false];
        }
        if (($result['__haocode_response_limited'] ?? false) === true) {
            return [
                'stdout' => '',
                'stderr' => 'Floo command response exceeded SDK capture limit.',
                'exitCode' => 1,
                'timedOut' => false,
                'aborted' => false,
                'outputLimited' => true,
            ];
        }

        $stdout = $result['stdout'];
        $stderr = $result['stderr'];
        $outputLimited = $result['truncated'];
        $outputLimited = $this->capExecOutput($stdout, 'stdout') || $outputLimited;
        $outputLimited = $this->capExecOutput($stderr, 'stderr') || $outputLimited;
        $timedOut = $result['timed_out'];

        return [
            'stdout' => $stdout,
            'stderr' => $stderr,
            'exitCode' => $timedOut ? 124 : ($outputLimited ? 1 : $result['exit_code']),
            'timedOut' => $timedOut,
            'aborted' => false,
            'outputLimited' => $outputLimited,
        ];
    }

    public function upload(string $localPath, string $remotePath): void
    {
        $content = file_get_contents($localPath);
        if ($content === false) {
            throw new \RuntimeException("Failed to read local file: {$localPath}");
        }
        $this->writeFile($remotePath, $content);
    }

    public function download(string $remotePath, string $localPath): void
    {
        $content = $this->readFile($remotePath);
        $dir = dirname($localPath);
        if (! is_dir($dir) && ! mkdir($dir, 0755, true)) {
            throw new \RuntimeException("Failed to create local directory: {$dir}");
        }
        if (file_put_contents($localPath, $content) === false) {
            throw new \RuntimeException("Failed to write local file: {$localPath}");
        }
    }

    public function close(): void
    {
        // Only end a sandbox this backend created, and only when the caller
        // asked for cleanup; a reattached sandbox keeps living until its
        // own lifetime ends or its owner terminates it.
        if (! $this->detached
            && $this->config->cleanup === 'always'
            && $this->client->ownsSandbox()) {
            $this->client->terminate();
        }
    }

    /** @internal */
    public function detach(): void
    {
        $this->detached = true;
    }

    /**
     * Durable lease identity only, never credentials.
     *
     * @return array<string, mixed>
     * @internal
     */
    public function exportLease(): array
    {
        $resolvedId = $this->client->sandboxId();

        return [
            'version' => 1,
            'provider' => 'floo',
            'identity' => [
                'sandbox_id' => $resolvedId,
                'remote_cwd' => $this->config->remoteCwd,
            ],
            'mode' => $this->config->mode,
            'remote_cwd' => $this->config->remoteCwd,
            'sync' => $this->config->sync,
            'cleanup' => $this->config->cleanup,
            'root' => null,
            'owns_root' => false,
            // Non-secret options only (auth re-read from env/caller on resume).
            'options' => array_filter([
                'sandboxId' => $resolvedId,
                'app' => $this->config->options['app'] ?? null,
                'orgId' => $this->config->options['orgId'] ?? null,
                'endpoint' => $this->config->options['endpoint'] ?? null,
                'network' => $this->config->options['network'] ?? null,
            ], static fn (mixed $v): bool => $v !== null && $v !== ''),
        ];
    }

    public function rootLabel(): string
    {
        return 'floo:'.$this->client->sandboxId();
    }

    private function buildPrunedFindCommand(string $cwd, bool $nullDelimited = false): string
    {
        $pruneTerms = [];
        foreach (self::IGNORED_DIRECTORY_NAMES as $name) {
            $pruneTerms[] = '-name '.escapeshellarg($name);
        }

        return 'find '.escapeshellarg($cwd)
            .' \\( -type d \\( '.implode(' -o ', $pruneTerms).' \\) -prune \\) -o -type f '
            .($nullDelimited ? '-print0' : '-print');
    }

    private function recordSearchMetadata(
        string $operation,
        bool $resultLimited,
        bool $outputLimited,
        int $resultLimit,
    ): void {
        SandboxSearchMetadata::record($this, [
            'provider' => 'floo',
            'operation' => $operation,
            'searchLimited' => $resultLimited || $outputLimited,
            'resultLimit' => $resultLimit,
            'resultLimited' => $resultLimited,
            'visitedLimit' => null,
            'visitedLimited' => false,
            'outputLimited' => $outputLimited,
            'residualDifferences' => [
                'Floo search prunes default heavy directories and runs through the exec API, so it attaches a machine.',
                'Floo search returns only the bounded result window; it does not provide the full candidate set after truncation.',
                ...($operation === 'glob'
                    ? ['Floo Glob follows remote traversal order rather than Local Glob newest-file ranking.']
                    : ['Floo Grep uses the remote grep regular-expression and text-file semantics.']),
            ],
        ]);
    }

    private function matchesSearchPath(string $file, string $cwd, string $pattern): bool
    {
        $pattern = trim($pattern);
        if (str_starts_with($pattern, './')) {
            $pattern = substr($pattern, 2);
        }
        $pattern = $pattern === '' ? '*' : $pattern;
        if (str_starts_with($pattern, '/')) {
            $candidate = $file;
        } else {
            $prefix = rtrim($cwd, '/').'/';
            $candidate = str_starts_with($file, $prefix) ? substr($file, strlen($prefix)) : $file;
        }

        return preg_match($this->globToPhpRegex($pattern), $candidate) === 1;
    }

    private function globToPhpRegex(string $pattern): string
    {
        $regex = '#^';
        $length = strlen($pattern);
        for ($offset = 0; $offset < $length; $offset++) {
            $character = $pattern[$offset];
            if ($character === '*') {
                if ($offset + 1 < $length && $pattern[$offset + 1] === '*') {
                    $offset++;
                    if ($offset + 1 < $length && $pattern[$offset + 1] === '/') {
                        $offset++;
                        $regex .= '(?:.*/)?';
                    } else {
                        $regex .= '.*';
                    }
                } else {
                    $regex .= '[^/]*';
                }
            } elseif ($character === '?') {
                $regex .= '[^/]';
            } else {
                $regex .= preg_quote($character, '#');
            }
        }

        return $regex.'$#';
    }

    private function capExecOutput(string &$output, string $streamName): bool
    {
        if (strlen($output) <= self::MAX_EXEC_OUTPUT_BYTES) {
            return false;
        }
        $output = substr($output, 0, self::MAX_EXEC_OUTPUT_BYTES)
            ."\n\n[{$streamName} truncated at ".self::MAX_EXEC_OUTPUT_BYTES.' bytes]';

        return true;
    }
}
