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
 * the sandbox workspace without a machine. Directory listings use the
 * file API too. Stat, delete, glob and grep use bounded remote commands.
 * Like AgentRun, this backend is not revision-aware:
 * SandboxWriteTool rechecks the remote bytes before writing and reports
 * writeSafety=recheck_only.
 *
 * @api
 */
final class FlooSandboxBackend implements SandboxBackendInterface
{
    private const MAX_EXEC_OUTPUT_BYTES = 100_000;
    private const MAX_SEARCH_RESULTS = 100;
    private const FIND_FILES = <<<'SH'
find "$1" -regextype posix-extended \
    \( -type d \( -name .git -o -name .hg -o -name .svn -o -name node_modules -o -name vendor -o -path '*/.claude/worktrees' \) -prune \) \
    -o -type f -regex "$2" -print0
SH;

    private FlooClient $client;
    private bool $detached = false;

    public function __construct(private readonly SandboxConfig $config, ?FlooClient $client = null)
    {
        $this->client = $client ?? FlooClient::fromOptions($config->options);
    }

    public function stat(string $path): array
    {
        $script = <<<'SH'
if [ -f "$1" ]; then stat -Lc 'file %s %Y' -- "$1"
elif [ -d "$1" ]; then stat -Lc 'dir 0 %Y' -- "$1"
elif [ -e "$1" ] || [ -L "$1" ]; then printf 'other 0 0'
else printf 'missing'; fi
SH;
        $result = $this->run(['sh', '-c', $script, 'sh', $path]);
        if ($result['exitCode'] !== 0) {
            throw new \RuntimeException('Floo stat failed: '.trim($result['stderr']));
        }

        $stat = trim($result['stdout']);
        if ($stat === 'missing') {
            return ['exists' => false];
        }

        if (! preg_match('/^(file|dir|other) (\d+) (-?\d+)$/', $stat, $fields)) {
            throw new \RuntimeException('Invalid Floo stat response.');
        }
        [, $type, $size, $mtime] = $fields;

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
        $result = $this->run(['rm', '-rf', '--', $path]);
        if ($result['exitCode'] !== 0) {
            throw new \RuntimeException('Floo delete failed: '.trim($result['stderr']));
        }
    }

    public function list(string $path): array
    {
        return $this->client->listFiles($path);
    }

    public function glob(string $pattern, ?string $path = null): array
    {
        SandboxSearchMetadata::begin($this);
        $result = $this->search($path, $pattern, self::MAX_SEARCH_RESULTS);
        $paths = explode("\0", $result['stdout']);
        array_pop($paths); // Ignore an incomplete record at the capture limit.
        $limited = count($paths) > self::MAX_SEARCH_RESULTS;
        $this->recordSearchMetadata('glob', $limited, $result['outputLimited'], self::MAX_SEARCH_RESULTS);

        return array_slice($paths, 0, self::MAX_SEARCH_RESULTS);
    }

    public function grep(string $pattern, ?string $path = null, ?string $glob = null, bool $caseInsensitive = false, int $limit = 250): array
    {
        SandboxSearchMetadata::begin($this);
        $limit = max(0, min($limit, 1000));
        if ($limit === 0) {
            $this->recordSearchMetadata('grep', true, false, 0);

            return [];
        }

        $result = $this->search($path, $glob, $limit, $pattern, $caseInsensitive);
        $lines = explode("\n", $result['stdout']);
        array_pop($lines);
        $matches = [];
        foreach ($lines as $line) {
            // grep -Z separates the filename from the line number with NUL.
            if (preg_match('/^([^\x00]+)\x00(\d+):(.*)$/D', $line, $parts)) {
                $matches[] = ['file' => $parts[1], 'line' => (int) $parts[2], 'text' => $parts[3]];
            }
        }
        $this->recordSearchMetadata('grep', count($matches) > $limit, $result['outputLimited'], $limit);

        return array_slice($matches, 0, $limit);
    }

    private function search(?string $path, ?string $glob, int $limit, ?string $pattern = null, bool $caseInsensitive = false): array
    {
        $cwd = $path ?? $this->config->remoteCwd;
        if (! str_starts_with($cwd, '/')) {
            $cwd = rtrim($this->config->remoteCwd, '/').'/'.$cwd;
        }
        $cwd = rtrim($cwd, '/') ?: '/';
        $glob = trim($glob ?? '');
        if (str_starts_with($glob, './')) {
            $glob = substr($glob, 2);
        }

        // Match the full path before applying head, so unrelated files
        // cannot consume the result window. Arguments stay out of shell code.
        $regex = str_starts_with($glob, '/') ? '' : preg_quote(rtrim($cwd, '/').'/');
        $regex .= strtr(preg_quote($glob === '' ? '**' : $glob), [
            '\*\*/' => '(.*/)?', '\*\*' => '.*', '\*' => '[^/]*', '\?' => '[^/]',
        ]);
        if ($pattern === null) {
            $script = self::FIND_FILES.' | head -z -n '.($limit + 1);
        } else {
            $script = self::FIND_FILES.' | xargs -0 -r grep -InHZ'.($caseInsensitive ? 'i' : '')
                .' -- "$3" | head -n '.($limit + 1);
        }
        $result = $this->run(['sh', '-c', $script, 'sh', $cwd, $regex, $pattern ?? '']);
        if ($result['timedOut']) {
            throw new \RuntimeException('Floo search timed out.');
        }
        if (! $result['outputLimited'] && ($result['exitCode'] !== 0 || ($result['stdout'] === '' && $result['stderr'] !== ''))) {
            throw new \RuntimeException('Floo search failed: '.trim($result['stderr']));
        }

        return $result;
    }

    public function exec(string $command, ?string $cwd = null, int $timeoutMs = 120000, ?callable $shouldAbort = null): array
    {
        return $this->run($command, $cwd ?? $this->config->remoteCwd, $timeoutMs, $shouldAbort);
    }

    /** @param string|list<string> $command */
    private function run(string|array $command, string $cwd = '/', int $timeoutMs = 30000, ?callable $shouldAbort = null): array
    {
        if ($shouldAbort !== null && $shouldAbort()) {
            return ['stdout' => '', 'stderr' => '', 'exitCode' => 130, 'timedOut' => false, 'aborted' => true, 'outputLimited' => false];
        }

        $result = $this->client->exec(
            $command,
            $cwd,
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
            'options' => ['network' => $this->config->options['network'] ?? 'blocked'],
        ];
    }

    public function rootLabel(): string
    {
        return 'floo:'.$this->client->sandboxId();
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
