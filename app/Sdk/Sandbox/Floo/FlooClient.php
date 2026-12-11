<?php

namespace HaoCode\Sdk\Sandbox\Floo;

use HaoCode\Support\Http\BoundedResponseBodyReader;
use Symfony\Component\HttpClient\HttpClient;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;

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
    // Each exec stream answers with its last MiB; JSON escaping can expand
    // that, so keep the transport buffer bounded but above a valid result.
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
            // Exec waits server-side for the command, so the transport must
            // outlive the longest command timeout the backend requests.
            'max_duration' => max($timeoutSeconds + 5, 35),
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
            app: (string) ($options['app'] ?? getenv('FLOO_APP_NAME') ?: getenv('FLOO_SANDBOX_APP') ?: 'hao-code'),
            sandboxId: isset($options['sandboxId']) && (string) $options['sandboxId'] !== ''
                ? (string) $options['sandboxId']
                : (getenv('FLOO_SANDBOX_ID') ?: null),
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
            'block_network' => $this->network === 'blocked',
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

    public function readFile(string $path): string
    {
        $result = $this->request(
            'GET',
            '/v1/orgs/sandboxes/'.$this->sandboxId().'/files/content',
            query: ['path' => $path],
        );

        $content = $result['content'] ?? null;
        if (! is_string($content)) {
            throw new \RuntimeException("Floo file read did not return content for {$path}.");
        }
        if (($result['encoding'] ?? 'utf-8') === 'base64') {
            $decoded = base64_decode($content, true);
            if ($decoded === false) {
                throw new \RuntimeException("Floo file read returned invalid base64 for {$path}.");
            }

            return $decoded;
        }

        return $content;
    }

    public function writeFile(string $path, string $content): void
    {
        $isUtf8 = mb_check_encoding($content, 'UTF-8');
        $this->request(
            'PUT',
            '/v1/orgs/sandboxes/'.$this->sandboxId().'/files/content',
            [
                'content' => $isUtf8 ? $content : base64_encode($content),
                'encoding' => $isUtf8 ? 'utf-8' : 'base64',
            ],
            query: ['path' => $path],
        );
    }

    /**
     * Run a shell command and wait for it to end.
     *
     * @return array{exit_code: int, stdout: string, stderr: string, timed_out: bool, truncated: bool}
     */
    public function exec(string $command, string $cwd, int $timeoutSeconds, ?callable $shouldAbort = null): array
    {
        $result = $this->request(
            'POST',
            '/v1/orgs/sandboxes/'.$this->sandboxId().'/exec',
            [
                'command' => ['sh', '-lc', $command],
                'workdir' => $cwd,
                'timeout' => max(1, min($timeoutSeconds, 1500)),
            ],
            shouldAbort: $shouldAbort,
            maxResponseBytes: self::MAX_COMMAND_RESPONSE_BYTES,
            // The server waits for the command; give the transport room.
            requestTimeoutSeconds: max(1, min($timeoutSeconds, 1500)) + 30,
        );
        if (($result['__haocode_aborted'] ?? false) === true
            || ($result['__haocode_response_limited'] ?? false) === true) {
            return $result;
        }
        if (! is_numeric($result['exit_code'] ?? null)) {
            throw new \RuntimeException('Floo exec response is missing a numeric exit_code.');
        }

        return [
            'exit_code' => (int) $result['exit_code'],
            'stdout' => (string) ($result['stdout'] ?? ''),
            'stderr' => (string) ($result['stderr'] ?? ''),
            'timed_out' => (bool) ($result['timed_out'] ?? false),
            'truncated' => (bool) ($result['truncated'] ?? false),
        ];
    }

    /** End the sandbox now: its commands stop and its files are deleted. */
    public function terminate(): void
    {
        if ($this->resolvedSandboxId === null) {
            return;
        }
        $this->request('DELETE', '/v1/orgs/sandboxes/'.$this->resolvedSandboxId);
        $this->resolvedSandboxId = null;
        $this->createdSandbox = false;
    }

    public function request(
        string $method,
        string $path,
        ?array $data = null,
        array $query = [],
        ?callable $shouldAbort = null,
        ?int $maxResponseBytes = null,
        ?int $requestTimeoutSeconds = null,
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

        $options = ['headers' => $headers];
        if ($data !== null) {
            $options['json'] = $data;
        }
        if ($requestTimeoutSeconds !== null) {
            $options['timeout'] = $requestTimeoutSeconds;
            $options['max_duration'] = $requestTimeoutSeconds + 5;
        }
        if ($maxResponseBytes !== null) {
            // Symfony otherwise buffers the entire successful command
            // response before the backend can enforce its capture limit.
            $options['buffer'] = false;
        }

        $response = $this->http->request($method, $url, $options);
        $body = null;
        $bodyLimited = false;
        if ($shouldAbort !== null || $maxResponseBytes !== null) {
            $received = $this->readStreamedResponse($response, $shouldAbort, $maxResponseBytes);
            if ($received['aborted']) {
                return ['__haocode_aborted' => true];
            }
            $status = $received['status'];
            $body = $received['body'];
            $bodyLimited = $received['limited'];
        } else {
            $status = $response->getStatusCode();
        }

        if ($status < 200 || $status >= 300) {
            $body ??= BoundedResponseBodyReader::read(
                $this->http,
                $response,
                self::MAX_ERROR_BODY_BYTES,
            );
            $decoded = $body !== '' ? json_decode($body, true) : null;
            $message = is_array($decoded)
                ? ($decoded['detail']['message'] ?? $decoded['message'] ?? $body)
                : $body;
            throw new \RuntimeException(
                "Floo HTTP {$status}: ".($message !== '' ? $message : 'request failed.'),
            );
        }

        if ($bodyLimited) {
            return ['__haocode_response_limited' => true];
        }
        $body ??= $response->getContent(false);
        if ($body === '') {
            return [];
        }
        $decoded = json_decode($body, true);

        return is_array($decoded) ? $decoded : [];
    }

    /**
     * @return array{status: int, body: string, aborted: bool, limited: bool}
     */
    private function readStreamedResponse(
        ResponseInterface $response,
        ?callable $shouldAbort,
        ?int $maxResponseBytes,
    ): array {
        $body = '';
        $status = null;
        foreach ($this->http->stream($response, 0.25) as $chunk) {
            if ($shouldAbort !== null && $shouldAbort()) {
                $response->cancel();

                return ['status' => 0, 'body' => '', 'aborted' => true, 'limited' => false];
            }
            if ($chunk->isTimeout()) {
                continue;
            }
            if ($chunk->getError() !== null) {
                throw new \RuntimeException('Floo response stream failed: '.$chunk->getError());
            }
            if ($chunk->isFirst()) {
                $status = $response->getStatusCode();
                continue;
            }
            if ($chunk->isLast()) {
                break;
            }

            $content = $chunk->getContent();
            $limit = $status !== null && ($status < 200 || $status >= 300)
                ? self::MAX_ERROR_BODY_BYTES
                : $maxResponseBytes;
            if ($limit !== null) {
                $remaining = $limit - strlen($body);
                if ($remaining <= 0 || strlen($content) > $remaining) {
                    if ($remaining > 0) {
                        $body .= substr($content, 0, $remaining);
                    }
                    $response->cancel();

                    return [
                        'status' => $status ?? $response->getStatusCode(),
                        'body' => $body,
                        'aborted' => false,
                        'limited' => true,
                    ];
                }
            }
            $body .= $content;
        }

        return [
            'status' => $status ?? $response->getStatusCode(),
            'body' => $body,
            'aborted' => false,
            'limited' => false,
        ];
    }
}
