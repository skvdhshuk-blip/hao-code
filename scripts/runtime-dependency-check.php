<?php

declare(strict_types=1);

namespace HaoCode\Scripts;

use HaoAi\Provider\StreamingProvider;
use HaoCode\Sdk\HaoCode;
use HaoCode\Services\Agent\AgentLoop;
use HaoCode\Support\Runtime\SdkRuntime;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Name;
use PhpParser\Node\Stmt\Function_;
use PhpParser\Node\Stmt\Namespace_;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\Parser;
use PhpParser\ParserFactory;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use SplFileInfo;

require_once dirname(__DIR__).'/vendor/autoload.php';

final class RuntimeDependencyCheck
{
    private readonly Parser $parser;

    public function __construct()
    {
        $this->parser = (new ParserFactory)->createForNewestSupportedVersion();
    }

    /** @return list<string> */
    public static function audit(string $projectRoot): array
    {
        $projectRoot = realpath($projectRoot) ?: throw new RuntimeException('Project root does not exist.');
        $checker = new self;
        $issues = [];
        foreach ([$projectRoot.'/app/Services', $projectRoot.'/app/Tools'] as $root) {
            foreach (self::phpFiles($root) as $path) {
                $source = file_get_contents($path);
                if (! is_string($source)) {
                    throw new RuntimeException("Unable to read {$path}.");
                }
                $relative = str_replace('\\', '/', substr($path, strlen($projectRoot) + 1));
                array_push($issues, ...$checker->scan($source, $relative));
            }
        }
        sort($issues);

        return $issues;
    }

    /** @return list<string> */
    private static function phpFiles(string $root): array
    {
        $files = [];
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($root, RecursiveDirectoryIterator::SKIP_DOTS),
        );
        foreach ($iterator as $file) {
            if ($file instanceof SplFileInfo && $file->isFile() && $file->getExtension() === 'php') {
                $files[] = $file->getPathname();
            }
        }

        return $files;
    }

    /** @return list<string> */
    public function scan(string $source, string $path): array
    {
        try {
            $nodes = (new NodeTraverser(new NameResolver))->traverse($this->parser->parse($source) ?? []);
        } catch (\PhpParser\Error $error) {
            return ["{$path}:{$error->getStartLine()} {$error->getRawMessage()}"];
        }

        $issues = [];
        $finder = new NodeFinder;
        foreach ($finder->findInstanceOf($nodes, Name\FullyQualified::class) as $reference) {
            $name = $reference->toString();
            $hint = self::forbiddenDependency($name, $path);
            if ($hint !== null) {
                $issues[] = "{$path}:{$reference->getStartLine()} references {$name}. {$hint}";
            }
        }

        // Only unconditional declarations prevent PHP's fallback to a global helper.
        $localFunctions = [];
        foreach ($nodes as $namespace) {
            if (! $namespace instanceof Namespace_ || $namespace->name === null) {
                continue;
            }
            foreach ($namespace->stmts as $statement) {
                if ($statement instanceof Function_) {
                    $localFunctions[$statement->namespacedName->toLowerString()] = true;
                }
            }
        }
        foreach ($finder->findInstanceOf($nodes, FuncCall::class) as $call) {
            if (! $call->name instanceof Name) {
                continue;
            }
            $local = $call->name->getAttribute('namespacedName');
            if ($local instanceof Name && isset($localFunctions[$local->toLowerString()])) {
                continue;
            }
            $helper = $call->name->toLowerString();
            if (in_array($helper, ['app', 'config', 'storage_path'], true)) {
                $issues[] = "{$path}:{$call->getStartLine()} calls global {$helper}(). Inject the service, settings or storage path instead.";
            }
        }

        return $issues;
    }

    private static function forbiddenDependency(string $name, string $path): ?string
    {
        if (strcasecmp($name, HaoCode::class) === 0 || strcasecmp($name, SdkRuntime::class) === 0) {
            return 'Inject the dependency at the SDK composition root.';
        }

        if ((str_starts_with($path, 'app/Tools/') || str_starts_with($path, 'app/Services/Run/'))
            && strcasecmp($name, AgentLoop::class) === 0) {
            return 'Use ToolUseContext or AgentLoopFactory, or pass the required run data.';
        }

        if (str_starts_with($path, 'app/Services/Agent/')) {
            foreach (['HaoCode\\Services\\Api\\', 'HaoAi\\Provider\\'] as $prefix) {
                // PHP ignores namespace case, but Composer needs the canonical prefix.
                if (strncasecmp($name, $prefix, strlen($prefix)) === 0
                    && is_subclass_of($prefix.substr($name, strlen($prefix)), StreamingProvider::class)) {
                    return 'Inject LlmProvider and let StreamingClient select the protocol.';
                }
            }
        }

        return null;
    }
}

if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === realpath(__FILE__)) {
    try {
        $issues = RuntimeDependencyCheck::audit(dirname(__DIR__));
        if ($issues !== []) {
            fwrite(STDERR, "Runtime dependency check failed:\n- ".implode("\n- ", $issues)."\n");
            exit(1);
        }
        fwrite(STDOUT, "OK: app/Services and app/Tools respect runtime dependency boundaries.\n");
    } catch (\Throwable $exception) {
        fwrite(STDERR, "Runtime dependency check failed: {$exception->getMessage()}\n");
        exit(1);
    }
}
