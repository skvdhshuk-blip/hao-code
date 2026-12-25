<?php

namespace HaoCode\Services\Memory;

use HaoCode\Services\Agent\ContextBudget;
use HaoCode\Services\Settings\SettingsManager;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Generate L0/L1/L2 tiered summaries for memory entries.
 *
 * Remote summaries require explicitly injected provider settings,
 * rule-based truncation otherwise. Supports Anthropic Messages API,
 * OpenAI Chat Completions, and native Google Gemini wire formats.
 */
class TieredSummarizer
{
    private const L0_MAX_TOKENS = 50;
    private const L1_MAX_TOKENS = 500;

    public function __construct(
        private readonly ?HttpClientInterface $httpClient = null,
        private readonly ?SettingsManager $settings = null,
    ) {}

    /**
     * Generate L0/L1 summaries for content.
     *
     * @return array{l0: string, l1: string, l0_tokens: int, l1_tokens: int, mode: string}
     */
    public function summarize(string $content): array
    {
        if ($content === '') {
            return [
                'l0' => '', 'l1' => '',
                'l0_tokens' => 0, 'l1_tokens' => 0,
                'mode' => 'empty',
            ];
        }

        $llmResult = $this->tryLlmSummarize($content);

        if ($llmResult !== null) {
            return $llmResult;
        }

        return $this->fallbackSummarize($content);
    }

    /**
     * Use the same multilingual estimate as the context window guard.
     */
    public function countTokens(string $text): int
    {
        return max(1, ContextBudget::estimateTextTokens($text));
    }

    private function tryLlmSummarize(string $content): ?array
    {
        $resolved = $this->resolveProviderConfig();
        if ($resolved === null) {
            return null;
        }

        ['apiKey' => $apiKey, 'baseUrl' => $baseUrl, 'model' => $model, 'provider' => $provider] = $resolved;

        if ($apiKey === '' || $apiKey === null) {
            return null;
        }

        $l0 = $this->callLlm(
            $apiKey, $baseUrl, $model, $provider,
            'Summarize the following into exactly ONE sentence (max 50 tokens). Be concise and factual.',
            $content,
            80,
        );

        if ($l0 === null) {
            return null;
        }

        $l1 = $this->callLlm(
            $apiKey, $baseUrl, $model, $provider,
            'Summarize the following into a structured overview with key points (max 500 tokens). Use bullet points where appropriate.',
            $content,
            600,
        );

        if ($l1 === null) {
            $l1 = $this->truncateToTokens($content, self::L1_MAX_TOKENS);
        }

        return [
            'l0' => $l0,
            'l1' => $l1,
            'l0_tokens' => $this->countTokens($l0),
            'l1_tokens' => $this->countTokens($l1),
            'mode' => 'llm',
        ];
    }

    private function fallbackSummarize(string $content): array
    {
        $l0 = $this->extractFirstSentence($content);
        $l0 = $this->truncateToTokens($l0, self::L0_MAX_TOKENS);

        $l1 = $this->truncateToTokens($content, self::L1_MAX_TOKENS);

        return [
            'l0' => $l0,
            'l1' => $l1,
            'l0_tokens' => $this->countTokens($l0),
            'l1_tokens' => $this->countTokens($l1),
            'mode' => 'fallback',
        ];
    }

    private function extractFirstSentence(string $text): string
    {
        $text = str_replace("\n", ' ', $text);
        $text = trim($text);

        if ($text === '') {
            return '';
        }

        if (preg_match('/^(.+?(?:[.!?](?=\s)|[。！？]))/su', $text, $matches)) {
            return trim($matches[1]);
        }

        return mb_substr($text, 0, 200);
    }

    private function truncateToTokens(string $text, int $maxTokens): string
    {
        if ($this->countTokens($text) <= $maxTokens) {
            return $text;
        }

        $low = 0;
        $high = min(mb_strlen($text), $maxTokens * 4);
        while ($low < $high) {
            $mid = intdiv($low + $high + 1, 2);
            if ($this->countTokens(mb_substr($text, 0, $mid).'...') <= $maxTokens) {
                $low = $mid;
            } else {
                $high = $mid - 1;
            }
        }

        return mb_substr($text, 0, $low).'...';
    }

    /**
     * Call LLM API for summarization. Supports Anthropic Messages, OpenAI Chat Completions, and Gemini.
     */
    private function callLlm(
        string $apiKey,
        string $baseUrl,
        string $model,
        string $provider,
        string $systemPrompt,
        string $userContent,
        int $maxTokens,
    ): ?string {
        try {
            $client = $this->httpClient ?? \Symfony\Component\HttpClient\HttpClient::create();

            if ($provider === 'anthropic') {
                return $this->callAnthropic($client, $apiKey, $baseUrl, $model, $systemPrompt, $userContent, $maxTokens);
            }
            if ($provider === 'gemini') {
                return $this->callGemini($client, $apiKey, $baseUrl, $model, $systemPrompt, $userContent, $maxTokens);
            }

            return $this->callOpenAiChat($client, $apiKey, $baseUrl, $model, $systemPrompt, $userContent, $maxTokens);
        } catch (\Throwable) {
            return null;
        }
    }

    private function callAnthropic(
        $client, string $apiKey, string $baseUrl, string $model,
        string $systemPrompt, string $userContent, int $maxTokens,
    ): ?string {
        $response = $client->request('POST', rtrim($baseUrl, '/') . '/v1/messages', [
            'headers' => [
                'x-api-key' => $apiKey,
                'anthropic-version' => '2023-06-01',
                'Content-Type' => 'application/json',
            ],
            'json' => [
                'model' => $model,
                'max_tokens' => $maxTokens,
                'system' => $systemPrompt,
                'messages' => [
                    ['role' => 'user', 'content' => $userContent],
                ],
            ],
            'timeout' => 30,
        ]);

        if ($response->getStatusCode() !== 200) {
            return null;
        }

        $data = $response->toArray();

        return $data['content'][0]['text'] ?? null;
    }

    private function callOpenAiChat(
        $client, string $apiKey, string $baseUrl, string $model,
        string $systemPrompt, string $userContent, int $maxTokens,
    ): ?string {
        $response = $client->request('POST', rtrim($baseUrl, '/') . '/chat/completions', [
            'headers' => [
                'Authorization' => 'Bearer ' . $apiKey,
                'Content-Type' => 'application/json',
            ],
            'json' => [
                'model' => $model,
                'messages' => [
                    ['role' => 'system', 'content' => $systemPrompt],
                    ['role' => 'user', 'content' => $userContent],
                ],
                'max_tokens' => $maxTokens,
                'temperature' => 0.3,
            ],
            'timeout' => 30,
        ]);

        if ($response->getStatusCode() !== 200) {
            return null;
        }

        $data = $response->toArray();

        return $data['choices'][0]['message']['content'] ?? null;
    }

    private function callGemini(
        $client, string $apiKey, string $baseUrl, string $model,
        string $systemPrompt, string $userContent, int $maxTokens,
    ): ?string {
        $response = $client->request('POST', \HaoAi\Provider\GeminiProvider::endpointUrl($baseUrl, $model, false), [
            'headers' => [
                'x-goog-api-key' => $apiKey,
                'Content-Type' => 'application/json',
            ],
            'json' => [
                'systemInstruction' => ['parts' => [['text' => $systemPrompt]]],
                'contents' => [['role' => 'user', 'parts' => [['text' => $userContent]]]],
                'generationConfig' => ['maxOutputTokens' => $maxTokens],
            ],
            'timeout' => 30,
        ]);

        if ($response->getStatusCode() !== 200) {
            return null;
        }

        $data = $response->toArray();
        $chunks = [];
        foreach ($data['candidates'][0]['content']['parts'] ?? [] as $part) {
            if (is_array($part) && empty($part['thought']) && is_string($part['text'] ?? null)) {
                $chunks[] = $part['text'];
            }
        }

        return $chunks !== [] ? implode('', $chunks) : null;
    }

    /** @return array{apiKey: string, baseUrl: string, model: string, provider: string}|null */
    private function resolveProviderConfig(): ?array
    {
        // Writing SDK memory must never select a remote endpoint from ambient credentials.
        if ($this->settings === null) {
            return null;
        }

        try {
            $provider = $this->settings->getProviderType();
            if (! in_array($provider, ['anthropic', 'openai_chat', 'gemini'], true)) {
                return null;
            }

            return [
                'apiKey' => $this->settings->getApiKey(),
                'baseUrl' => $this->settings->getBaseUrl(),
                'model' => $this->settings->getModel(),
                'provider' => $provider,
            ];
        } catch (\Throwable) {
            return null;
        }
    }
}
