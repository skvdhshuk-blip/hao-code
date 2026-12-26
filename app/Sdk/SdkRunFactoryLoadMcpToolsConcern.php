<?php

namespace HaoCode\Sdk;

use HaoCode\Services\Agent\AgentLoopFactory;
use HaoCode\Services\Agent\AgentRunContext;
use HaoCode\Services\Api\LlmProvider;
use HaoCode\Services\Api\PooledProvider;
use HaoCode\Services\Api\SettingsAwareProvider;
use HaoCode\Services\Api\StreamingClient;
use HaoCode\Services\Cost\BudgetLedger;
use HaoCode\Services\Cost\UsageAccumulator;
use HaoCode\Services\Mcp\McpConnectionException;
use HaoCode\Services\Mcp\McpConnectionManager;
use HaoCode\Services\Mcp\McpServerConfigManager;
use HaoCode\Services\Settings\SettingsManager;
use HaoCode\Sdk\Internal\RunCapabilityGuard;
use HaoCode\Sdk\Internal\RunCapabilityResolver;
use HaoCode\Sdk\Sandbox\SandboxManager;
use HaoCode\Tools\Mcp\ListMcpResourcesTool;
use HaoCode\Tools\Mcp\McpDynamicTool;
use HaoCode\Tools\Mcp\ReadMcpResourceTool;
use HaoCode\Tools\ToolInputSchema;
use HaoCode\Tools\ToolRegistry;
use HaoCode\Tools\WebFetch\WebFetchTool;

trait SdkRunFactoryLoadMcpToolsConcern
{

    /**
     * Load MCP connections and dynamic tools for one isolated SDK run.
     *
     * @return array{0: array<int, \HaoCode\Contracts\ToolInterface>, 1: ?McpConnectionManager}
     */
    private static function loadMcpTools(HaoCodeConfig $config, string $projectDirectory): array
    {
        $filter = $config->toolFilter() ?? static fn (string $name): bool => true;
        $connectAll = ($config->sandbox === null && in_array('*', $config->allowedTools, true))
            || $filter('ListMcpResourcesTool') || $filter('ReadMcpResourceTool');
        $requestedNames = array_values(array_filter(
            $config->allowedTools,
            static fn (string $name): bool => str_starts_with($name, 'mcp__') && $filter($name),
        ));
        if (! $connectAll && $requestedNames === []) {
            return [[], null];
        }

        $configuredGlobal = \HaoCode\Support\Runtime\SdkRuntime::config('haocode.global_settings_path');
        $configManager = new McpServerConfigManager(
            $projectDirectory,
            is_string($configuredGlobal) && trim($configuredGlobal) !== '' ? $configuredGlobal : null,
            $config->mcpServers,
        );
        $servers = $configManager->listServers();
        if ($servers === []) {
            foreach ($requestedNames as $toolName) {
                if (! str_ends_with($toolName, '*')) {
                    throw McpConnectionException::application(
                        "Explicitly allowed MCP tool has no configured server: {$toolName}"
                    );
                }
            }

            return [[], null];
        }

        $connectionManager = new McpConnectionManager($configManager);
        try {
            $tools = self::connectMcpTools($connectionManager, $servers, $requestedNames, $connectAll, $filter);

            return [$tools, $connectionManager];
        } catch (\Throwable $e) {
            $connectionManager->disconnectAll();
            throw $e;
        }
    }

    /**
     * @param list<string> $requestedNames
     * @param callable(string): bool $filter
     * @return list<\HaoCode\Contracts\ToolInterface>
     */
    private static function connectMcpTools(
        McpConnectionManager $connectionManager,
        array $servers,
        array $requestedNames,
        bool $connectAll,
        callable $filter,
    ): array {
        foreach ($servers as $server) {
            $prefix = McpConnectionManager::buildToolName($server['name'], '');
            $isAllowed = $connectAll;
            $requiresExact = false;
            foreach ($requestedNames as $toolName) {
                if (str_ends_with($toolName, '*')) {
                    $wildcardPrefix = substr($toolName, 0, -1);
                    if (str_starts_with($prefix, $wildcardPrefix) || str_starts_with($wildcardPrefix, $prefix)) {
                        $isAllowed = true;
                    }
                } elseif (str_starts_with($toolName, $prefix)) {
                    $isAllowed = true;
                    $requiresExact = true;
                    break;
                }
            }
            if (! $server['enabled'] || ! $isAllowed) {
                continue;
            }

            try {
                $connectionManager->connectByName($server['name']);
            } catch (McpConnectionException $e) {
                if ($requiresExact && ! $connectAll) {
                    throw $e;
                }
                // Connection failures remain available through the manager.
            }
        }
        $tools = [];
        $registeredNames = [];

        foreach ($connectionManager->discoverAllTools() as $definition) {
            if (! $filter($definition['qualifiedName'])) {
                continue;
            }
            if (isset($registeredNames[$definition['qualifiedName']])) {
                throw McpConnectionException::protocol(
                    "MCP tool name collision after normalization: {$definition['qualifiedName']}"
                );
            }
            $registeredNames[$definition['qualifiedName']] = true;

            $schema = ToolInputSchema::make($definition['inputSchema']);
            try {
                $schema->assertValidDefinition();
            } catch (\InvalidArgumentException) {
                if (in_array($definition['qualifiedName'], $requestedNames, true)) {
                    throw McpConnectionException::protocol(
                        "Explicitly allowed MCP tool has an invalid input schema: {$definition['qualifiedName']}"
                    );
                }
                $connectionManager->recordInvalidToolSchema($definition['qualifiedName']);

                continue;
            }

            $tools[] = new McpDynamicTool(
                qualifiedName: $definition['qualifiedName'],
                serverName: $definition['serverName'],
                toolName: $definition['toolName'],
                toolDescription: $definition['description'],
                inputJsonSchema: $definition['inputSchema'],
                annotations: $definition['annotations'],
                connectionManager: $connectionManager,
            );
        }

        foreach ($requestedNames as $requestedName) {
            if (str_ends_with($requestedName, '*')) {
                continue;
            }
            if (! isset($registeredNames[$requestedName])) {
                throw McpConnectionException::application(
                    "Explicitly allowed MCP tool was not discovered: {$requestedName}"
                );
            }
        }

        if ($filter('ListMcpResourcesTool')) {
            $tools[] = new ListMcpResourcesTool($connectionManager);
        }
        if ($filter('ReadMcpResourceTool')) {
            $tools[] = new ReadMcpResourceTool($connectionManager);
        }

        return $tools;
    }
}
