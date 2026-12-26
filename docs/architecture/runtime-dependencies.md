# Runtime dependency rules

This document describes how the SDK depends on the shared agent loop and model adapters.

## Layers

```mermaid
flowchart TD
    Config["HaoCode / Conversation"] -->|"HaoCodeConfig"| Spec["RunSpec · config + limits"]
    Runner["Runner"] -->|"Agent + RunOptions"| Spec
    Spec --> Factory["SdkRunFactory"]
    Factory --> Agent["AgentLoopFactory / AgentLoop"]
    Factory --> Guard["RunCapabilityGuard / RunCapabilityResolver"]
    Agent --> Core["hao-agent-core · TurnLoop"]
    Agent --> Query["QueryEngine"]
    Query --> Guard
    Query --> Provider["hao-ai · LlmProvider"]
    Guard --> Capabilities["hao-ai · ProviderCapabilityRegistry"]
    Client["StreamingClient"] -. "implements" .-> Provider
    Client --> Registry["hao-ai · ProviderRegistry"]
    Client --> Adapters["SDK adapters for hao-ai providers"]
```

## Rules

1. Public SDK definitions remain stable data and facade APIs. Additive options must preserve existing defaults and must not expose provider wire objects.
2. `RunSpec` retains the supplied `HaoCodeConfig` or builds one from `Agent` and `RunOptions`. `SdkRunFactory` assembles runtime services from that configuration and its validated limits. `RunSpecTest` checks the conversion with a non-default value for every public constructor parameter.
3. `Sdk\Internal\RunCapabilityGuard` is the run-scoped authority. It combines `HaoCodeConfig`, the current `SettingsManager`, the real assembled tool names, sandbox settings, permission mode, and budget pricing through `RunCapabilityResolver`.
4. `HaoAi\Capability` resolves provider, model and endpoint facts from `HaoAi\Model\ResolvedProviderConfig`. The compatibility aliases in `app/Support/Runtime/model-aliases.php` keep existing PHP type declarations and exception handlers working.
5. Agent services consume `LlmProvider`. The dependency check rejects concrete protocol adapters here, direct `AgentLoop` references in tools and run storage, and SDK globals in services and tools.
6. `StreamingClient` dispatches through `ProviderRegistry`. Adding another wire adapter must not add provider selection branches to `AgentLoop` or `QueryEngine`.
7. Requested capability preflight runs before provider construction, sandbox creation and MCP connection setup. After assembly, the guard binds the exact `ToolRegistry` names. Runtime mutations are atomic, and `QueryEngine` invokes the guard again at the final provider-I/O boundary.
8. `SettingsManager` implements `HaoAi\Provider\ProviderSettings` and owns the active provider identity. `StreamingClient`, `PooledProvider`, capability validation, tracing, and cost tracking resolve it at request time.
9. Unknown model or custom endpoint capabilities remain `unknown`. Preflight rejects only capabilities marked `unsupported`.
10. Tests own the conformance contract. Every registered provider runs the same normal-case matrix and the same fault categories, including transport interruption.
11. Host and sandbox `Read` implementations share `BoundedTextFileReader` for line counting, window bounds, cancellation, hashing, and output limits. Backends own byte access; tools own path policy, content-type support, receipts, and presentation.
12. `ContextBuilder` owns generic prompt assembly, memory, Skill disclosure, output style, and the final prompt budget. A `ContextPresetInterface` owns scenario-specific prompt fragments. `CodingContextPreset` remains the default; `GenericContextPreset` is selected only by the explicit `contextPreset` run contract. The selected preset is inherited by forks and persisted in run snapshots.
13. `ToolInterface::call()` returns `ToolResult`. Hooks, truncation, persistence, IPC, callbacks, and background-agent decoration transform that immutable result without rebuilding it from strings. `SdkTool::handle(): string` remains the v1 compatibility adapter.
14. `ToolRegistry` is the tool identity authority. Registration validates the stable name and root input schema; duplicate names fail unless the composition root calls explicit `replace()` for a framework-owned backend substitution. Capability preflight consumes the registry's validated manifest, not a second list assembled from config.
15. A child registry is derived only from the parent's already assembled registry. Filtering may remove tools; child configuration cannot add a missing name, swap its implementation, open another MCP set, or create an independent sandbox.
16. `AgentTurnLoop` passes model, answer and tool callbacks to `HaoAgent\Core\Loop\TurnLoop`. The SDK owns approvals, history, persistence and sandbox policy. Neither standalone package depends on `hao-code`.

## Built-in tools and sandbox selection

`SandboxToolPolicy::builtins()` lists each base implementation in prompt order.
Declare it as `shared`, `hostOnly`, or `replace` with its sandbox class.
`SdkRuntime` checks the actual tool name at registration. The SDK filter and
preflight consult the same policy before connecting to external services.
`ToolRegistryResolutionTest` compares both the registered names and the public
`SandboxRuntime::RESERVED_TOOL_NAMES` list with the declarations. Run-specific
tools, custom tools and MCP tools still use the assembled registry.

## Memory summaries

`TieredSummarizer` keeps memory local unless given explicit provider settings.
It owns the two prompts, token limits and fallback. `SimpleCompletionClient::forMemory()`
only enables the existing Anthropic, OpenAI Chat and Gemini protocols. It delegates
headers, payloads and visible-text extraction to `hao-ai`'s `TextCompletion`.
`MemorySummaryHttpClient` preserves a 30-second timeout and the existing Chat
gateway contract of `{baseUrl}/chat/completions` with temperature 0.3. These
overrides apply only to memory requests.

## Filesystem and search capability matrix

The common invariant is deliberately smaller than a universal filesystem API.
`Read` shares bounded text scanning; `Glob` and `Grep` retain backend-specific
search behavior because their schemas, traversal facilities, and result facts
are not equivalent.

| Runtime | Path and byte authority | `Read` invariant | `Glob` / `Grep` behavior that remains backend-owned |
| --- | --- | --- | --- |
| Host | Canonical host paths and host file handles | `BoundedTextFileReader` owns line windows, output bounds, cancellation, and content hash | Host Glob applies project ignore rules, traversal/time limits, and mtime ordering; Host Grep supports context lines, file types, multiline search, and offsets |
| Local sandbox | Sandbox root mapped to local storage | Same bounded scanner; sandbox tool owns remote-path policy and read receipts | Local backend performs bounded traversal and returns sandbox paths; sandbox tool exposes the common reduced search schema and limitation metadata |
| Native sandbox | Isolated runtime with a local filesystem adapter | Same sandbox Read contract | Delegates file search to its filesystem adapter; process isolation does not redefine search semantics |
| Tokimo | Tokimo filesystem protocol | Same sandbox Read contract | Delegates to the Tokimo protocol and preserves runner response/output bounds |
| AgentRun | Remote AgentRun API plus bounded remote commands | Same line/output contract over remote bytes | Remote command capabilities, visit/result caps, and incomplete-result metadata remain explicit backend facts |

Consequently, no `ReadableFilesystem` / `SearchableFilesystem` facade is added
until at least one more invariant is truly shared. Tool names and user-visible
result shapes remain stable without pretending that all backends have the host
search feature set.

## Change gate

Changes to these boundaries must keep all of the following green:

```bash
composer run quality:dependency-direction
php scripts/sdk-bc-check.php --verify
./vendor/bin/phpunit tests/Unit/CapabilityArchitectureTest.php
./vendor/bin/phpunit tests/Provider
composer test
```

The architecture test checks typed dependency boundaries. Behavioral integration
tests prove preflight side-effect ordering, actual tool-manifest binding,
runtime rollback, request-boundary validation, and provider dispatch.
