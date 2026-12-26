# SDK Demo Suite

18 demos covering the HaoCode SDK and its standalone packages.

## Prerequisites

```bash
composer install          # from repo root
```

## Environment Variables

| Demo | Required Env | Optional Env |
|------|-------------|--------------|
| 01–08, 10, 15 | `ANTHROPIC_API_KEY` | — |
| 07 | `ANTHROPIC_API_KEY` | `ANTHROPIC_API_KEY_2` (second key for pool) |
| 09 | — (npx + @modelcontextprotocol/server-filesystem) | — |
| 13, 16, 19 | — | — |
| 17 | `HAOCODE_QUEUE_DB` and `pdo_sqlite` | `ANTHROPIC_API_KEY` for the consumer |
| 18 | `FLOO_API_KEY` or `FLOO_KEY` and sandbox access | `FLOO_ORG_ID` |
| 20 | `DEEPSEEK_API_KEY` | — |
| 21 | `GEMINI_API_KEY` | — |
| 15 | `ANTHROPIC_API_KEY` | `OPENAI_API_KEY` |

All demos print `[skip]` to stderr and exit 0 when required env is absent.

## Demo Index

| # | File | Feature | Needs Key |
|---|------|---------|-----------|
| 01 | `01-one-shot.php` | `HaoCode::query()` single call + metadata | ANTHROPIC |
| 02 | `02-streaming.php` | `HaoCode::stream()` + text callbacks | ANTHROPIC |
| 03 | `03-conversation.php` | Multi-turn conversation + `HaoCode::resume()` | ANTHROPIC |
| 04 | `04-structured.php` | `HaoCode::structured()` JSON schema output | ANTHROPIC |
| 05 | `05-custom-tool.php` | Custom `SdkTool` subclass | ANTHROPIC |
| 06 | `06-abort.php` | `AbortController` mid-stream cancellation | ANTHROPIC |
| 07 | `07-credential-pool.php` | `CredentialPool` multi-key round-robin | ANTHROPIC |
| 08 | `08-apply-patch.php` | `apply_patch` envelope format | ANTHROPIC |
| 09 | `09-mcp-client.php` | MCP client connecting to filesystem server | npx |
| 10 | `10-human-interrupt.php` | Durable tool approval and resume | ANTHROPIC |
| 13 | `13-execpolicy.php` | YAML policy + `PolicyMatcher` deny example | — |
| 15 | `15-provider-matrix.php` | Cross-provider alignment (anthropic/openai/openai_chat) | ANTHROPIC |
| 16 | `16-goal-verification.php` | Offline invoice check with a PHP verifier and a single revision | — |
| 17 | `17-queue-worker.php` | Host-owned SQLite queue with a single local consumer | Worker only |
| 18 | `18-floo-sandbox.php` | Remote file round trip and command execution on Floo, with cleanup | FLOO |
| 19 | [`19-standalone-agent.php`](19-standalone-agent.php) | Offline order lookup with `hao-agent-core`, `hao-ai` and one PHP tool | — |
| 20 | [`20-deepseek.php`](20-deepseek.php) | Official DeepSeek Flash with tools and thinking disabled | `DEEPSEEK_API_KEY` |
| 21 | [`21-gemini.php`](21-gemini.php) | Native Google Gemini REST API (`gemini-2.5-flash`) | `GEMINI_API_KEY` |

## Running

If you adapt Demo 05 to wrap a command, return UTF-8 text from `handle()`.
For binary output, encode the bytes explicitly if the model needs them intact.
The SDK [replaces invalid UTF-8 sequences](../../docs/SDK.md#callbacks) in tool
results sent to the model.

To try the server from Demo 09 for a single SDK run, pass its definition in
`new HaoCodeConfig(mcpServers: ['demo-fs' => $definition], allowedTools: ['mcp__demo_fs__*'])`.
In a sandbox, use `allowedTools: ['*', 'mcp__demo_fs__list_directory']` to
enable the default wildcard selection plus just that one host MCP tool.
Call `HaoCode::previewPrompt($config)` to check the discovered tools. For a
custom model, you can set `contextWindow` on the same config and inspect
`$result->contextWindow` after the query.

Demo 18 creates a live Floo sandbox and can consume credits when a Floo key is set.

```bash
# Offline demo with development dependencies
php examples/sdk-suite/16-goal-verification.php

# Offline agent using only the two standalone packages
php examples/sdk-suite/19-standalone-agent.php

# Single live demo
php examples/sdk-suite/01-one-shot.php

# All demos
for f in examples/sdk-suite/*.php; do
  echo "--- $f ---"
  php "$f"
done

# With key
ANTHROPIC_API_KEY=sk-ant-... php examples/sdk-suite/01-one-shot.php

# With multiple providers (demo 15)
ANTHROPIC_API_KEY=sk-ant-... OPENAI_API_KEY=sk-... php examples/sdk-suite/15-provider-matrix.php
```

## Single-machine queue

Demo 17 accepts prompts on standard input and runs them with tools disabled.
The consumer makes live requests. Use a private local directory. The database
stores prompts and answers in plain text. Keep credentials in the environment.

```bash
export HAOCODE_QUEUE_DB="$(mktemp -d)/agent.sqlite"
job=$(printf '%s\n' 'Explain a MySQL UNIQUE constraint.' | php examples/sdk-suite/17-queue-worker.php enqueue)
php examples/sdk-suite/17-queue-worker.php once
php examples/sdk-suite/17-queue-worker.php status "$job"
```

Use `work` in place of `once` to keep consuming jobs. A second consumer exits
with code 75 while the first holds the lock. Producers can enqueue during a
model call. A restart marks unfinished `running` jobs `unknown`. Check the
external result before resubmitting. A normal model return is `completed`,
other termination reasons are `failed`, and a thrown exception is `unknown`.
This example assumes one machine and one queue file. The host supervises
the process and decides how to handle an uncertain outcome.
