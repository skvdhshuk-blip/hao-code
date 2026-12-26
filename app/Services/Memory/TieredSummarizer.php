<?php

namespace HaoCode\Services\Memory;

use HaoCode\Services\Agent\ContextBudget;
use HaoCode\Services\Api\SimpleCompletionClient;
use HaoCode\Services\Settings\SettingsManager;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Generate L0/L1/L2 tiered summaries for memory entries.
 *
 * Remote summaries require explicitly injected provider settings.
 * Otherwise memory stays local, even when credentials are present.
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
        if ($this->settings === null) {
            return null;
        }

        $client = SimpleCompletionClient::forMemory($this->settings, $this->httpClient);
        if ($client === null) {
            return null;
        }

        $l0 = $client->complete(
            'Summarize the following into exactly ONE sentence (max 50 tokens). Be concise and factual.',
            $content,
            80,
        );

        if ($l0 === null) {
            return null;
        }

        $l1 = $client->complete(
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
}
