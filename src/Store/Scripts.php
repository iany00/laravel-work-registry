<?php

declare(strict_types=1);

namespace Iany00\WorkRegistry\Store;

use RuntimeException;

/**
 * Loads the Lua scripts from resources/lua, each prefixed with the shared prelude.
 *
 * @internal
 */
final class Scripts
{
    /** @var array<string, string> */
    private static array $cache = [];

    public static function get(string $name): string
    {
        return self::$cache[$name] ??= self::read('_lib')."\n".self::read($name);
    }

    private static function read(string $name): string
    {
        $path = dirname(__DIR__, 2)."/resources/lua/{$name}.lua";
        $source = is_file($path) ? file_get_contents($path) : false;

        if ($source === false) {
            throw new RuntimeException("Missing Lua script [{$path}].");
        }

        return $source;
    }
}
