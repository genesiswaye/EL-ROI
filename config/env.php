<?php
/**
 * Minimal .env loader for StudentLancer.
 *
 * Reads KEY=VALUE pairs from the project-root .env file (never committed)
 * into an in-memory map. Real environment variables (e.g. set by Apache
 * SetEnv or the hosting panel) take precedence over the file.
 *
 * Usage:  require_once __DIR__ . '/env.php';  env('DB_HOST', 'localhost');
 */

if (!function_exists('env')) {

    function sl_load_env_file(string $path): array
    {
        $vars = [];
        if (!is_readable($path)) {
            return $vars;
        }
        foreach (file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
            $line = trim($line);
            if ($line === '' || $line[0] === '#') {
                continue;
            }
            $pos = strpos($line, '=');
            if ($pos === false) {
                continue;
            }
            $key = trim(substr($line, 0, $pos));
            if (strncmp($key, 'export ', 7) === 0) {
                $key = trim(substr($key, 7));
            }
            $value = trim(substr($line, $pos + 1));
            $len = strlen($value);
            if ($len >= 2 && ($value[0] === '"' || $value[0] === "'") && $value[$len - 1] === $value[0]) {
                $value = substr($value, 1, -1);
            } elseif ($len > 0 && $value[0] === '#') {
                $value = ''; // KEY=   # only a comment
            } else {
                // strip trailing inline comment: VALUE  # comment
                $hash = strpos($value, ' #');
                if ($hash !== false) {
                    $value = rtrim(substr($value, 0, $hash));
                }
            }
            $vars[$key] = $value;
        }
        return $vars;
    }

    /**
     * Get a configuration value.
     * Lookup order: real environment variable → .env file → $default.
     * "true"/"false"/"null" strings are converted to their PHP values.
     */
    function env(string $key, $default = null)
    {
        static $fileVars = null;
        if ($fileVars === null) {
            $fileVars = sl_load_env_file(dirname(__DIR__) . DIRECTORY_SEPARATOR . '.env');
        }

        $value = getenv($key);
        if ($value === false) {
            $value = $_SERVER[$key] ?? $_ENV[$key] ?? $fileVars[$key] ?? null;
        }
        if ($value === null || $value === '') {
            return $default;
        }

        switch (strtolower((string)$value)) {
            case 'true':
                return true;
            case 'false':
                return false;
            case 'null':
                return null;
        }
        return $value;
    }
}
