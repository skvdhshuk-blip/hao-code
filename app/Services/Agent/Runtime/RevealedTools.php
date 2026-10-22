<?php

namespace HaoCode\Services\Agent\Runtime;

/**
 * Tool names discovered mid-run by ToolSearch.
 *
 * A deferred tool is not advertised in request.tools until its name is added
 * here; the next request rebuilds the tool list with the revealed names. This
 * matters for OpenAI-compatible providers, which reject a tool call for a tool
 * absent from the request, unlike Anthropic's native tool_reference flow.
 *
 * @internal
 */
final class RevealedTools
{
    /** @var array<string, true> */
    private array $names = [];

    public function reveal(string $name): void
    {
        $name = trim($name);
        if ($name !== '') {
            $this->names[$name] = true;
        }
    }

    /** @param iterable<string> $names */
    public function revealMany(iterable $names): void
    {
        foreach ($names as $name) {
            $this->reveal((string) $name);
        }
    }

    /** @return list<string> */
    public function snapshot(): array
    {
        $names = array_keys($this->names);
        sort($names);

        return $names;
    }

    public function has(string $name): bool
    {
        return isset($this->names[$name]);
    }

    public function reset(): void
    {
        $this->names = [];
    }
}
