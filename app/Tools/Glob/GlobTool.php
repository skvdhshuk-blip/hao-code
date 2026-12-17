<?php

namespace HaoCode\Tools\Glob;

use HaoCode\Support\Filesystem\GitignoreMatcher;
use HaoCode\Tools\BaseTool;
use HaoCode\Tools\ToolInputSchema;
use HaoCode\Tools\ToolResult;
use HaoCode\Tools\ToolUseContext;

class GlobTool extends BaseTool
{
    private const MAX_RESULTS = 100;
    private const MAX_VISITED_FILES = 20_000;
    private const GLOB_TIMEOUT_SECONDS = 10.0;
    private const MAX_PATTERN_LENGTH = 512;
    private const MAX_BRACE_EXPANSIONS = 256;
    private const IGNORED_DIRECTORIES = [
        '.git',
        '.hg',
        '.svn',
        '.claude/worktrees',
        '.data/worktrees',
        '.cache',
        '.next',
        '.nuxt',
        '.venv',
        '__pycache__',
        'node_modules',
        'vendor',
        'target',
        'dist',
        'build',
        'library',
        'temp',
    ];

    public function name(): string
    {
        return 'Glob';
    }

    public function description(): string
    {
        return <<<DESC
Fast file pattern matching tool that works with any codebase size.

- Supports glob patterns like "**/*.js" or "src/**/*.ts"
- Returns matching file paths sorted by modification time
- Use this tool when you need to find files by name patterns
DESC;
    }

    public function inputSchema(): ToolInputSchema
    {
        return ToolInputSchema::make([
            'type' => 'object',
            'properties' => [
                'pattern' => [
                    'type' => 'string',
                    'description' => 'The glob pattern to match files against (e.g., "**/*.js")',
                ],
                'path' => [
                    'type' => 'string',
                    'description' => 'The directory to search in. Defaults to current working directory.',
                ],
            ],
            'required' => ['pattern'],
        ]);
    }

    public function call(array $input, ToolUseContext $context): ToolResult
    {
        $pattern = $this->normalizePattern($input['pattern']);
        $path = $this->resolvePath(
            $input['path'] ?? $context->workingDirectory,
            $context->workingDirectory,
        );

        if (!is_dir($path)) {
            return ToolResult::error("Directory does not exist: {$path}");
        }
        if (strlen($pattern) > self::MAX_PATTERN_LENGTH) {
            return ToolResult::error('Glob pattern is too long; narrow the search pattern.');
        }

        [$searchDir, $searchPattern] = $this->narrowSearchRoot($path, $pattern);
        if (! is_dir($searchDir)) {
            return ToolResult::success("No files matched pattern: {$pattern}");
        }

        try {
            $regexPatterns = array_map(
                fn (string $expandedPattern): string => $this->globToRegex($expandedPattern),
                $this->expandBracePatterns($searchPattern),
            );
        } catch (\LengthException $e) {
            return ToolResult::error($e->getMessage());
        }

        $matches = [];
        $totalCount = 0;
        $visitedEntries = 0;
        $truncatedByVisitLimit = false;
        $aborted = false;
        $timedOut = false;
        $deadline = microtime(true) + self::GLOB_TIMEOUT_SECONDS;
        try {
            $gitignoreMatcher = GitignoreMatcher::forSearchRoot($path, 'Glob');
        } catch (\LengthException $e) {
            return ToolResult::error($e->getMessage());
        }
        try {
            $this->globRecursive(
                $searchDir,
                $regexPatterns,
                $gitignoreMatcher,
                $matches,
                $totalCount,
                $visitedEntries,
                $truncatedByVisitLimit,
                $context->isAborted(...),
                $aborted,
                $deadline,
                $timedOut,
            );
        } catch (\UnexpectedValueException|\RuntimeException|\LengthException $e) {
            return ToolResult::error("Unable to search path {$path}: {$e->getMessage()}");
        }
        if ($aborted) {
            return ToolResult::aborted('Glob search aborted.');
        }
        if ($timedOut) {
            return ToolResult::error(
                'Glob search timed out after '.self::GLOB_TIMEOUT_SECONDS.' seconds. '
                .'Narrow the path or pattern to continue.',
            );
        }

        if (empty($matches)) {
            if ($truncatedByVisitLimit) {
                return ToolResult::error(
                    'Glob search stopped after visiting '.self::MAX_VISITED_FILES
                    .' filesystem entries. Narrow your path or pattern to continue.',
                );
            }

            return ToolResult::success("No files matched pattern: {$pattern}");
        }

        // Sort by modification time (most recent first)
        usort($matches, function ($a, $b) {
            return filemtime($b) - filemtime($a);
        });

        $truncated = $totalCount > self::MAX_RESULTS || $truncatedByVisitLimit;

        $output = "Found {$totalCount} file(s) matching '{$pattern}'";
        if ($truncated) {
            $output .= " (showing first ".self::MAX_RESULTS.")";
        }
        $output .= ":\n\n";

        foreach ($matches as $match) {
            $relative = $this->relativePath($match, $path);
            $output .= "  {$relative}\n";
        }

        if ($truncatedByVisitLimit) {
            $output .= "\n[Search stopped after visiting ".self::MAX_VISITED_FILES." filesystem entries. Narrow your path or pattern to continue.]";
        } elseif ($truncated) {
            $output .= "\n[" . ($totalCount - self::MAX_RESULTS) . " more files not shown. Narrow your pattern to see more.]";
        }

        return ToolResult::success($output);
    }

    public function backfillObservableInput(array $input, ToolUseContext $context): array
    {
        $input['path'] = $this->resolvePath(
            is_string($input['path'] ?? null) ? $input['path'] : $context->workingDirectory,
            $context->workingDirectory,
        );

        return $input;
    }

    /**
     * @param list<string> $regexPatterns
     * @param list<string> $matches
     */
    private function globRecursive(
        string $dir,
        array $regexPatterns,
        GitignoreMatcher $gitignoreMatcher,
        array &$matches,
        int &$totalCount,
        int &$visitedEntries,
        bool &$truncatedByVisitLimit,
        ?callable $shouldAbort = null,
        bool &$aborted = false,
        ?float $deadline = null,
        bool &$timedOut = false,
    ): void
    {
        if (!is_dir($dir)) {
            return;
        }

        $directory = new \RecursiveDirectoryIterator($dir, \RecursiveDirectoryIterator::SKIP_DOTS);
        $filter = new \RecursiveCallbackFilterIterator(
            $directory,
            function (\SplFileInfo $current) use ($dir, $gitignoreMatcher): bool {
                $relativePath = $this->relativePath($current->getPathname(), $dir);

                if ($this->isIgnoredPath($relativePath)) {
                    return false;
                }

                if ($gitignoreMatcher->isIgnored($current->getPathname(), $current->isDir())) {
                    return $current->isDir()
                        && $gitignoreMatcher->shouldDescendForNegation($current->getPathname());
                }

                return ! $current->isDir() || ! $current->isLink();
            },
        );
        $iterator = new \RecursiveIteratorIterator(
            $filter,
            \RecursiveIteratorIterator::SELF_FIRST,
            \RecursiveIteratorIterator::CATCH_GET_CHILD,
        );

        foreach ($iterator as $file) {
            if ($shouldAbort !== null && $shouldAbort()) {
                $aborted = true;
                break;
            }
            if ($deadline !== null && microtime(true) >= $deadline) {
                $timedOut = true;
                break;
            }

            $visitedEntries++;
            if ($visitedEntries > self::MAX_VISITED_FILES) {
                $truncatedByVisitLimit = true;
                break;
            }

            if ($file->isDir()) {
                continue;
            }

            $pathname = $file->getPathname();
            $relativePath = $this->relativePath($pathname, $dir);
            if (! $file->isFile() || $file->isLink()) {
                continue;
            }
            foreach ($regexPatterns as $regexPattern) {
                if (preg_match($regexPattern, $relativePath)) {
                    $totalCount++;
                    $this->addTopMatch($matches, $pathname);
                    break;
                }
            }
        }
    }

    /** @param list<string> $matches */
    private function addTopMatch(array &$matches, string $path): void
    {
        $matches[] = $path;
        usort($matches, static fn (string $a, string $b): int => filemtime($b) <=> filemtime($a));
        if (count($matches) > self::MAX_RESULTS) {
            array_pop($matches);
        }
    }

    /** @return array{0: string, 1: string} */
    private function narrowSearchRoot(string $basePath, string $pattern): array
    {
        if (str_contains($pattern, '..') || str_starts_with($pattern, '/')) {
            return [$basePath, $pattern];
        }
        $segments = explode('/', $pattern);
        if (count($segments) < 2) {
            return [$basePath, $pattern];
        }
        $prefix = [];
        while (count($segments) > 1 && strpbrk($segments[0], '*?[{') === false && $segments[0] !== '') {
            $prefix[] = array_shift($segments);
        }
        if ($prefix === []) {
            return [$basePath, $pattern];
        }

        return [rtrim($basePath, '/').'/'.implode('/', $prefix), implode('/', $segments)];
    }

    private function isIgnoredPath(string $relativePath): bool
    {
        $relativePath = str_replace('\\', '/', ltrim($relativePath, '/'));
        $wrapped = '/'.$relativePath.'/';
        foreach (self::IGNORED_DIRECTORIES as $ignored) {
            if (str_contains($wrapped, '/'.$ignored.'/')) {
                return true;
            }
        }

        return false;
    }

    private function relativePath(string $filePath, string $basePath): string
    {
        $windowsStyle = DIRECTORY_SEPARATOR === '\\'
            || preg_match('/^[A-Za-z]:[\\\\\\/]/', $filePath) === 1
            || preg_match('/^[A-Za-z]:[\\\\\\/]/', $basePath) === 1
            || str_starts_with($filePath, '\\\\')
            || str_starts_with($basePath, '\\\\');

        if ($windowsStyle) {
            $filePath = str_replace('\\', '/', $filePath);
            $basePath = str_replace('\\', '/', $basePath);
        }

        $basePath = rtrim($basePath, '/');
        $prefix = $basePath.'/';
        $matchesPrefix = $windowsStyle
            ? strncasecmp($filePath, $prefix, strlen($prefix)) === 0
            : str_starts_with($filePath, $prefix);

        return $matchesPrefix ? substr($filePath, strlen($prefix)) : $filePath;
    }

    private function normalizePattern(string $pattern): string
    {
        $pattern = trim($pattern);

        if (str_starts_with($pattern, './')) {
            return substr($pattern, 2);
        }

        return $pattern;
    }

    private function globToRegex(string $pattern): string
    {
        // Translate wildcards one character at a time so literal text cannot
        // collide with an internal replacement token.
        $regex = '#^';
        $length = strlen($pattern);
        for ($offset = 0; $offset < $length; $offset++) {
            $character = $pattern[$offset];
            if ($character === '*') {
                if ($offset + 1 < $length && $pattern[$offset + 1] === '*') {
                    $offset++;
                    if ($offset + 1 < $length && $pattern[$offset + 1] === '/') {
                        $offset++;
                        $regex .= '(?:.*/)?';
                    } else {
                        $regex .= '.*';
                    }
                } else {
                    $regex .= '[^/]*';
                }

                continue;
            }

            if ($character === '?') {
                $regex .= '[^/]';

                continue;
            }

            $regex .= preg_quote($character, '#');
        }

        return $regex . '$#';
    }

    /**
     * @return array<int, string>
     */
    private function expandBracePatterns(string $pattern): array
    {
        $expanded = $this->expandBracePatternsBounded($pattern, self::MAX_BRACE_EXPANSIONS);
        if (count($expanded) > self::MAX_BRACE_EXPANSIONS) {
            throw new \LengthException(
                'Glob brace expansion is too broad; narrow the pattern to fewer alternatives.',
            );
        }

        return array_values(array_unique($expanded));
    }

    /**
     * @return list<string>
     */
    private function expandBracePatternsBounded(string $pattern, int $limit): array
    {
        if (! preg_match('/\{([^{}]+)\}/', $pattern, $matches, PREG_OFFSET_CAPTURE)) {
            return [$pattern];
        }

        $brace = $matches[0][0];
        $braceOffset = $matches[0][1];
        $options = explode(',', $matches[1][0]);
        $prefix = substr($pattern, 0, $braceOffset);
        $suffix = substr($pattern, $braceOffset + strlen($brace));

        $expanded = [];
        foreach ($options as $option) {
            foreach ($this->expandBracePatternsBounded($prefix . $option . $suffix, $limit) as $variant) {
                $expanded[] = $variant;
                if (count($expanded) > $limit) {
                    return $expanded;
                }
            }
        }

        return array_values(array_unique($expanded));
    }

    public function isReadOnly(array $input): bool
    {
        return true;
    }

    public function getActivityDescription(array $input): ?string
    {
        return 'Searching for ' . ($input['pattern'] ?? 'files');
    }

    public function isSearchOrReadCommand(array $input): array
    {
        return ['isSearch' => true, 'isRead' => false, 'isList' => true];
    }
}
