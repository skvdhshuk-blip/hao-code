<?php

namespace HaoCode\Services\Lsp;

/**
 * Basic LSP client that communicates with language servers via stdio.
 * Supports: goToDefinition, findReferences, hover, documentSymbol.
 */
class LspClient
{
    private static array $servers = [];

    /**
     * Get or create an LSP server process.
     */
    public static function getServer(string $language, ?string $workspace = null): ?LspServerProcess
    {
        $root = realpath($workspace ?? (getcwd() ?: '.'));
        if ($root === false || ! is_dir($root)) {
            throw new \RuntimeException('LSP workspace directory is unavailable.');
        }
        $key = $language."\0".$root;
        if (isset(self::$servers[$key]) && self::$servers[$key]->isRunning()) {
            return self::$servers[$key];
        }
        unset(self::$servers[$key]);

        $command = self::getServerCommand($language);
        if ($command === null) {
            return null;
        }

        $server = new LspServerProcess($command);
        if ($server->initialize($root)) {
            self::$servers[$key] = $server;

            return $server;
        }

        return null;
    }

    /**
     * Map language to LSP server command.
     *
     * @return list<string>|null
     */
    private static function getServerCommand(string $language): ?array
    {
        return match ($language) {
            'typescript', 'javascript', 'ts', 'js' => self::findCommand([
                ['typescript-language-server', '--stdio'],
                ['npx', 'typescript-language-server', '--stdio'],
            ]),
            'php' => self::findCommand([['phpactor', 'language-server'], ['phan', '--language-server-on-stdin']]),
            'python', 'py' => self::findCommand([['pylsp'], ['pyright-langserver', '--stdio'], ['pyright']]),
            'go' => self::findCommand([['gopls']]),
            'rust' => self::findCommand([['rust-analyzer']]),
            'java' => self::findCommand([['jdtls']]),
            default => null,
        };
    }

    /**
     * @param list<list<string>> $commands
     * @return list<string>|null
     */
    private static function findCommand(array $commands): ?array
    {
        foreach ($commands as $cmd) {
            $binary = $cmd[0] ?? '';
            if (self::isExecutableOnPath($binary)) {
                return $cmd;
            }
        }
        return null;
    }

    private static function isExecutableOnPath(string $binary): bool
    {
        if ($binary === '' || str_contains($binary, "\0")) {
            return false;
        }

        if (str_contains($binary, DIRECTORY_SEPARATOR)) {
            return is_file($binary) && is_executable($binary);
        }

        $path = getenv('PATH');
        if (! is_string($path) || $path === '') {
            return false;
        }

        $extensions = [''];
        if (PHP_OS_FAMILY === 'Windows') {
            $pathext = getenv('PATHEXT');
            $extensions = array_filter(explode(';', is_string($pathext) && $pathext !== '' ? $pathext : '.COM;.EXE;.BAT;.CMD'));
            array_unshift($extensions, '');
        }

        foreach (explode(PATH_SEPARATOR, $path) as $directory) {
            if ($directory === '') {
                continue;
            }
            foreach ($extensions as $extension) {
                $candidate = rtrim($directory, DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR.$binary.$extension;
                if (is_file($candidate) && is_executable($candidate)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Detect language from file extension.
     */
    public static function detectLanguage(string $filePath): string
    {
        $ext = pathinfo($filePath, PATHINFO_EXTENSION);
        return match ($ext) {
            'ts', 'tsx' => 'typescript',
            'js', 'jsx', 'mjs' => 'javascript',
            'php' => 'php',
            'py', 'pyi', 'pyw' => 'python',
            'go' => 'go',
            'rs' => 'rust',
            'java' => 'java',
            'c', 'h' => 'c',
            'cpp', 'cc', 'cxx', 'hpp' => 'cpp',
            'rb' => 'ruby',
            'swift' => 'swift',
            'kt' => 'kotlin',
            'scala' => 'scala',
            default => 'unknown',
        };
    }

    /**
     * Shutdown all server processes.
     */
    public static function shutdownAll(): void
    {
        foreach (self::$servers as $server) {
            $server->shutdown();
        }
        self::$servers = [];
    }
}
