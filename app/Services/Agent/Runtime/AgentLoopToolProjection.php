<?php

namespace HaoCode\Services\Agent\Runtime;

use HaoCode\Services\Agent\AgentRunContext;
use HaoCode\Services\Agent\ToolOrchestrator;

use HaoCode\Contracts\DeferredToolInterface;
use HaoCode\Tools\Structured\SubmitStructuredResultTool;
use HaoCode\Tools\ToolRegistry;

/**
 * The tools one model turn advertises: skill scope, deferred reveals and the
 * structured-answer tool, resolved in one place.
 *
 * @internal
 */
final class AgentLoopToolProjection
{
    public function __construct(
        private readonly ToolRegistry $registry,
        private readonly ToolOrchestrator $orchestrator,
        private readonly ?AgentRunContext $runContext,
        private readonly RevealedTools $revealed,
        private readonly bool $forceNoTools = false,
    ) {}

    /** @return list<string> */
    public function effectiveAllowedTools(): array
    {
        $allowed = $this->orchestrator->getAdvertisedAllowedTools()
            ?? array_keys($this->registry->getAllTools());
        if ($this->registry->has('Skill') && ! in_array('Skill', $allowed, true)) {
            $allowed[] = 'Skill';
        }
        if ($this->submitToolSpec() !== null
            && ! in_array(SubmitStructuredResultTool::NAME, $allowed, true)) {
            $allowed[] = SubmitStructuredResultTool::NAME;
        }
        if ($this->usesDeferredTools() && ! in_array('ToolSearch', $allowed, true)) {
            $allowed[] = 'ToolSearch';
        }

        return $allowed;
    }

    /** @return array<int, array<string, mixed>> */
    public function activeApiTools(): array
    {
        $deferred = $this->usesDeferredTools();
        $tools = $this->registry->toApiTools(
            $deferred ? $this->revealed->snapshot() : null,
        );
        $submit = $this->submitToolSpec();
        $allowed = $this->orchestrator->getAdvertisedAllowedTools();
        if ($allowed === null) {
            return $this->withSubmit($tools, $submit);
        }

        $allowed[] = 'Skill';
        if ($deferred) {
            $allowed[] = 'ToolSearch';
        }
        $filtered = array_values(array_filter(
            $tools,
            static fn (array $tool): bool => in_array((string) ($tool['name'] ?? ''), $allowed, true),
        ));

        return $this->withSubmit($filtered, $submit);
    }

    /** @return array<int, array<string, mixed>> */
    public function structuredOnlyApiTools(): array
    {
        $submit = $this->submitToolSpec();

        return $submit === null ? [] : [$submit];
    }

    /** @return array<string, mixed>|null */
    private function submitToolSpec(): ?array
    {
        if ($this->runContext?->responseSchema === null) {
            return null;
        }

        foreach ($this->registry->toApiTools() as $tool) {
            if (($tool['name'] ?? null) === SubmitStructuredResultTool::NAME) {
                return $tool;
            }
        }

        return null;
    }

    /**
     * @param  array<int, array<string, mixed>>  $tools
     * @param  array<string, mixed>|null  $submit
     * @return array<int, array<string, mixed>>
     */
    private function withSubmit(array $tools, ?array $submit): array
    {
        if ($submit === null) {
            return $tools;
        }
        foreach ($tools as $tool) {
            if (($tool['name'] ?? null) === SubmitStructuredResultTool::NAME) {
                return $tools;
            }
        }
        $tools[] = $submit;

        return $tools;
    }

    /** Whether this registry can discover its deferred tools. */
    private function usesDeferredTools(): bool
    {
        if (! $this->registry->has('ToolSearch')) {
            return false;
        }
        $deferred = 0;
        foreach ($this->registry->getAllTools() as $tool) {
            if ($tool instanceof DeferredToolInterface) {
                $deferred++;
            }
        }

        // A handful of MCP tools is cheaper to advertise than to make the
        // model discover; defer only when the catalog is large enough to pay
        // for the extra ToolSearch round trip.
        return $deferred >= 8;
    }
}
