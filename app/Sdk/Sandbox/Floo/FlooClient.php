<?php

namespace HaoCode\Sdk\Sandbox\Floo;

use Symfony\Component\HttpClient\HttpClient;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Minimal client for the Floo sandbox REST API
 * (https://getfloo.com/docs/api-reference/sandboxes/create-org-sandbox).
 *
 * A sandbox belongs to one of the org's apps, made on first use. Its files
 * live in a workspace that needs no machine; a micro-VM attaches while a
 * command runs. Auth is a Floo API key as a Bearer token, plus an optional
 * X-Floo-Org-Id header when the key can act in more than one org.
 *
 * @internal
 */
final class FlooClient
{
    private const MAX_ERROR_BODY_BYTES = 64 * 1024;
    private const MAX_FILE_RESPONSE_BYTES = 16 * 1024 * 1024;
    // Floo returns the last MiB of each stream before JSON escaping.
    private const MAX_COMMAND_RESPONSE_BYTES = 4 * 1024 * 1024;

    private HttpClientInterface $http;
    private ?string $resolvedSandboxId = null;
    private bool $createdSandbox = false;

    public function __construct(
        private readonly ?string $apiKey = null,
        private readonly string $app = 'hao-code',
        private readonly ?string $sandboxId = null,
        private readonly ?string $orgId = null,
        private readonly ?string $endpoint = null,
        private readonly int $timeoutSeconds = 30,
        private readonly int $lifetimeSeconds = 3600,
        private readonly string $size = 'small',
        private readonly string $network = 'blocked',
        ?HttpClientInterface $httpClient = null,
    ) {
        $this->http = $httpClient ?? HttpClient::create([
            'timeout' => $timeoutSeconds,
            'max_duration' => $timeoutSeconds + 5,
        ]);
    }

    public static function fromOptions(array $options, ?HttpClientInterface $httpClient = null): self
    {
        $apiKey = isset($options['apiKey']) && (string) $options['apiKey'] !== ''
            ? (string) $options['apiKey']
            : (getenv('FLOO_API_KEY') ?: getenv('FLOO_KEY') ?: null);
        if ($apiKey === null) {
            throw new \InvalidArgumentException('Floo sandbox requires apiKey or FLOO_API_KEY.');
        }

        return new self(
            apiKey: $apiKey,
            app: (string) ($options['app'] ?? 'hao-code'),
            sandboxId: $options['sandboxId'] ?? null,
            orgId: isset($options['orgId']) && (string) $options['orgId'] !== ''
                ? (string) $options['orgId']
                : (getenv('FLOO_ORG_ID') ?: null),
            endpoint: isset($options['endpoint']) ? (string) $options['endpoint'] : null,
            timeoutSeconds: (int) ($options['timeoutSeconds'] ?? 30),
            lifetimeSeconds: (int) ($options['lifetimeSeconds'] ?? 3600),
            size: (string) ($options['size'] ?? 'small'),
            network: (string) ($options['network'] ?? 'blocked'),
            httpClient: $httpClient,
        );
    }

    public function sandboxId(): string
    {
        if ($this->resolvedSandboxId !== null) {
            return $this->resolvedSandboxId;
        }
        if ($this->sandboxId !== null && $this->sandboxId !== '') {
            return $this->resolvedSandboxId = $this->sandboxId;
        }

        $created = $this->request('POST', '/v1/orgs/sandboxes', [
            'app' => $this->app,
            'timeout' => max(1, min($this->lifetimeSeconds, 86400)),
            'size' => $this->size,
            'block_network' => $this->network !== 'allow-all',
        ]);
        $id = $created['id'] ?? null;
        if (! is_string($id) || $id === '') {
            throw new \RuntimeException('Floo sandbox creation did not return an id.');
        }
        $this->createdSandbox = true;

        return $this->resolvedSandboxId = $id;
    }

    /** Whether this client created the sandbox (vs. reattaching by id). */
    public function ownsSandbox(): bool
    {
        return $this->createdSandbox;
    }

    private function sandboxPath(): string
    {
        $id = $this->sandboxId();
        if ($id === '.' || $id === '..' || str_contains($id, '/')) {
            throw new \InvalidArgumentException('Invalid Floo sandbox ID.');
        }

        return '/v1/orgs/sandboxes/'.rawurlencode($id);
    }

    /** @return list<string> */
    public function listFiles(string $path): array
    {
        $result = $this->request(
            'GET',
            $this->sandboxPath().'/files',
            query: ['path' => $path],
            maxResponseBytes: self::MAX_FILE_RESPONSE_BYTES,
        );
        if (! is_array($result['files'] ?? null)) {
            throw new \RuntimeException("Floo directory listing did not return files for {$path}.");
        }
        $paths = [];
        foreach ($result['files'] as $entry) {
            $name = $entry['name'] ?? null;
            if (! is_string($name) || $name === '' || $name === '.' || $name === '..' || str_contains($name, '/')) {
                throw new \RuntimeException('Invalid Floo directory entry.');
            }
            $paths[] = rtrim($path, '/').'/'.$name;
        }
        sort($paths, SORT_STRING);

        return $paths;
    }

    public function readFile(string $path): string
    {
        $result = $this->request(
            'GET',
            $this->sandboxPath().'/files/content',
            query: ['path' => $path],
            maxResponseBytes: self::MAX_FILE_RESPONSE_BYTES,
        );

        $content = $result['content'] ?? null;
        if (! is_string($content)) {
            throw new \RuntimeException("Floo file read did not return content for {$path}.");
        }
        $encoding = $result['encoding'] ?? 'utf-8';
        if ($encoding === 'base64') {
            $decoded = base64_decode($content, true);
            if ($decoded === false) {
                throw new \RuntimeException("Floo file read returned invalid base64 for {$path}.");
            }

            return $decoded;
        }
        if ($encoding !== 'utf-8') {
            throw new \RuntimeException('Unsupported Floo file encoding.');
        }

        return $content;
    }

    public function writeFile(string $path, string $content): void
    {
        $isUtf8 = preg_match('//u', $content) === 1;
        $this->request(
            'PUT',
            $this->sandboxPath().'/files/content',
            [
                'content' => $isUtf8 ? $content : base64_encode($content),
                'encoding' => $isUtf8 ? 'utf-8' : 'base64',
            ],
            query: ['path' => $path],
        );
    }

    /**
     * @param string|list<string> $command
     */
    public function exec(string|array $command, string $cwd, int $timeoutSeconds, ?callable $shouldAbort = null): array
    {
        $timeoutSeconds = max(1, min($timeoutSeconds, 1500));
        $path = $this->sandboxPath().'/exec';
        if ($shouldAbort !== null && $shouldAbort()) {
            return ['__haocode_aborted' => true];
        }
        $result = $this->request(
            'POST',
            $path,
            [
                'command' => is_string($command) ? ['sh', '-lc', $command] : $command,
                'workdir' => $cwd,
                'timeout' => $timeoutSeconds,
            ],
            shouldAbort: $shouldAbort,
            maxResponseBytes: self::MAX_COMMAND_RESPONSE_BYTES,
            // The server waits for the command; give the transport room.
            execTimeoutSeconds: $timeoutSeconds + 30,
        );
        if (($result['__haocode_aborted'] ?? false) === true
            || ($result['__haocode_response_limited'] ?? false) === true) {
            return $result;
        }
        if (! is_int($result['exit_code'] ?? null)
            || ! is_string($result['stdout'] ?? null)
            || ! is_string($result['stderr'] ?? null)
            || ! is_bool($result['timed_out'] ?? null)
            || ! is_bool($result['truncated'] ?? null)) {
            throw new \RuntimeException('Invalid Floo exec response.');
        }

        return $result;
    }

    /** End the sandbox now: its commands stop and its files are deleted. */
    public function terminate(): void
    {
        if ($this->resolvedSandboxId === null) {
            return;
        }
        $this->request('POST', $this->sandboxPath().'/terminate');
        $this->resolvedSandboxId = null;
        $this->createdSandbox = false;
    }

    private function request(
        string $method,
        string $path,
        ?array $data = null,
        array $query = [],
        ?callable $shouldAbort = null,
        int $maxResponseBytes = 65536,
        ?int $execTimeoutSeconds = null,
    ): array {
        $base = $this->endpoint !== null && trim($this->endpoint) !== ''
            ? rtrim($this->endpoint, '/')
            : 'https://api.getfloo.com';
        $url = $base.'/'.ltrim($path, '/');
        if ($query !== []) {
            $url .= '?'.http_build_query($query, '', '&', PHP_QUERY_RFC3986);
        }

        $headers = ['User-Agent' => 'HaoCode-Floo-Sandbox/1.0'];
        if ($this->apiKey !== null && $this->apiKey !== '') {
            $headers['Authorization'] = 'Bearer '.$this->apiKey;
        }
        if ($this->orgId !== null && $this->orgId !== '') {
            $headers['X-Floo-Org-Id'] = $this->orgId;
        }
        if ($data !== null) {
            $headers['Content-Type'] = 'application/json';
        }

        $options = ['headers' => $headers, 'buffer' => false, 'max_redirects' => 0];
        if ($data !== null) {
            $options['json'] = $data;
        }
        if ($execTimeoutSeconds !== null) {
            $options['timeout'] = $execTimeoutSeconds;
            $options['max_duration'] = $execTimeoutSeconds + 5;
        }

        $response = $this->http->request($method, $url, $options);
        $status = 0;
        $body = '';
        $limit = $maxResponseBytes;
        do {
            // Symfony ends this stream iteration on an idle tick. Poll the
            // same response again until the command actually finishes.
            $waiting = false;
            foreach ($this->http->stream($response, $shouldAbort !== null ? 0.25 : null) as $chunk) {
                // Consume an idle tick even on abort. Symfony throws on
                // destruction of an uninspected timeout chunk.
                $waiting = $chunk->isTimeout();
                if ($shouldAbort !== null && $shouldAbort()) {
                    $response->cancel();

                    return ['__haocode_aborted' => true];
                }
                if ($waiting) {
                    if ($shouldAbort === null) {
                        $response->cancel();
                        throw new \RuntimeException('Floo request timed out.');
                    }
                    continue;
                }
                if ($chunk->isFirst()) {
                    $status = $response->getStatusCode();
                    if ($status < 200 || $status >= 300) {
                        $limit = self::MAX_ERROR_BODY_BYTES;
                    }
                    continue;
                }
                if ($chunk->isLast()) {
                    break;
                }
                $content = $chunk->getContent();
                $remaining = $limit - strlen($body);
                if (strlen($content) > $remaining) {
                    $response->cancel();
                    if ($status < 200 || $status >= 300) {
                        $body .= substr($content, 0, $remaining);
                        break;
                    }
                    if ($execTimeoutSeconds !== null) {
                        return ['__haocode_response_limited' => true];
                    }
                    throw new \RuntimeException('Floo response exceeded the SDK download limit.');
                }
                $body .= $content;
            }
        } while ($waiting);

        if ($status < 200 || $status >= 300) {
            $decoded = json_decode($body, true);
            $message = $decoded['detail']['message'] ?? $decoded['message'] ?? $decoded['detail'] ?? $body;
            if (! is_string($message) || $message === '') {
                $message = 'request failed.';
            }
            throw new \RuntimeException("Floo HTTP {$status}: ".$message);
        }
        if ($body === '') {
            return [];
        }
        $decoded = json_decode($body, true);
        if (! is_array($decoded)) {
            throw new \RuntimeException('Invalid Floo JSON response.');
        }

        return $decoded;
    }
}
