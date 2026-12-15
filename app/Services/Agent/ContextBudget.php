<?php

namespace HaoCode\Services\Agent;

/**
 * 在请求模型前估算可见上下文大小并执行硬上限保护。
 *
 * @internal
 */
final class ContextBudget
{
    public const MAX_ESTIMATED_INPUT_TOKENS = 167_000;

    // A provider-independent reserve per visual input. Transport bytes are not text tokens.
    private const IMAGE_RESERVE = 2048;

    private const TRUNCATION_MARKER = "\n[... context truncated by Hao Code budget ...]";

    public static function safeInputLimit(int $contextWindow, int $maxOutputTokens): int
    {
        $contextWindow = max(1, $contextWindow);
        $maxOutputTokens = max(0, $maxOutputTokens);
        $safetyMargin = max(4_000, (int) ceil($contextWindow * 0.05));

        return max(1, $contextWindow - $maxOutputTokens - $safetyMargin);
    }

    public static function estimateTokens(array $systemPrompt, array $messages, array $tools): int
    {
        $images = 0;
        foreach ($messages as $index => $message) {
            if (is_array($message['content'] ?? null)) {
                $images += self::stripImages($messages[$index]['content']);
            }
        }
        $json = json_encode(
            ['system' => $systemPrompt, 'messages' => $messages, 'tools' => $tools],
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES,
        );

        if ($json === false) {
            throw new \RuntimeException('Cannot encode model input as JSON: '.json_last_error_msg());
        }

        return self::estimateTextTokens($json) + $images * self::IMAGE_RESERVE;
    }

    /** Roughly four ASCII characters or one non-ASCII character per token. */
    public static function estimateTextTokens(string $text): int
    {
        $chars = mb_strlen($text);
        $multibyte = $chars === strlen($text) ? 0 : preg_match_all('/[^\x00-\x7f]/u', $text);

        return (int) ceil(($chars - $multibyte) / 4) + $multibyte;
    }

    /** Only remove image blocks in message content, never similarly shaped tool arguments. */
    private static function stripImages(array &$blocks): int
    {
        $count = 0;
        foreach ($blocks as $index => $block) {
            if (($block['type'] ?? '') === 'image') {
                $blocks[$index] = ['type' => 'image'];
                $count++;
            } elseif (($block['type'] ?? '') === 'tool_result' && is_array($block['content'] ?? null)) {
                $count += self::stripImages($blocks[$index]['content']);
            }
        }

        return $count;
    }

    public static function truncateFragment(string $content, int $maxChars): string
    {
        if (mb_strlen($content) <= $maxChars) {
            return $content;
        }

        return mb_substr($content, 0, $maxChars).self::TRUNCATION_MARKER;
    }
}
