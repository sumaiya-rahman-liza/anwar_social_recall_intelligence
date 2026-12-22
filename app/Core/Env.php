<?php
declare(strict_types=1);

/** .env reader. Same shape as the marketing app's, so .env files look alike. */
final class Env
{
    private static array $vars = [];
    private static array $loaded = [];

    /**
     * Load one env file. May be called more than once: bootstrap loads
     * .env and then .env.local as an overlay, because keys kept being
     * edited in .env.local in the reasonable belief that something read
     * it, and nothing did. Later files win -- except that an empty
     * value never erases a populated one, so a templated "KEY=" line
     * cannot silently kill a real key loaded before it.
     */
    public static function load(string $path): void
    {
        if (isset(self::$loaded[$path])) return;
        self::$loaded[$path] = true;
        if (!is_readable($path)) return;

        foreach (file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
            $line = trim($line);
            if ($line === '' || $line[0] === '#') continue;
            $eq = strpos($line, '=');
            if ($eq === false) continue;
            $k = trim(substr($line, 0, $eq));
            $v = trim(substr($line, $eq + 1));
            // strip one layer of matching quotes, nothing cleverer
            if (strlen($v) > 1 && ($v[0] === '"' || $v[0] === "'") && $v[-1] === $v[0]) {
                $v = substr($v, 1, -1);
            }
            if ($v === '' && (self::$vars[$k] ?? '') !== '') continue;
            self::$vars[$k] = $v;
        }
    }

    public static function get(string $key, string $default = ''): string
    {
        // An empty line in .env ("KEY=") must not shadow a populated
        // process variable: `??` does not fall through for '', so a
        // compose-provided key died the moment the same name appeared
        // blank in the file. Empty means unset, wherever it came from.
        $v = self::$vars[$key] ?? '';
        if ($v === '') $v = getenv($key);
        return ($v === false || $v === null || $v === '') ? $default : (string)$v;
    }

    public static function int(string $key, int $default = 0): int
    {
        $v = self::get($key, '');
        return $v === '' ? $default : (int)$v;
    }

    public static function bool(string $key, bool $default = false): bool
    {
        $v = strtolower(self::get($key, ''));
        if ($v === '') return $default;
        return in_array($v, ['1', 'true', 'yes', 'on'], true);
    }
}
