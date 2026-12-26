<?php

declare(strict_types=1);

namespace HaoCode\Services\Api;

use Symfony\Component\HttpClient\DecoratorTrait;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;

/** Preserve the memory gateway contract without changing session title requests. @internal */
final class MemorySummaryHttpClient implements HttpClientInterface
{
    use DecoratorTrait;

    public function request(string $method, string $url, array $options = []): ResponseInterface
    {
        $options['timeout'] = 30;

        // TextCompletion adds /v1. Memory callers supply the complete gateway prefix.
        $chatPath = '/v1/chat/completions';
        if (str_ends_with($url, $chatPath)) {
            $url = substr($url, 0, -strlen($chatPath)).'/chat/completions';
            $options['json']['temperature'] = 0.3;
        }

        return $this->client->request($method, $url, $options);
    }
}
