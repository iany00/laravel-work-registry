<?php

declare(strict_types=1);

namespace Iany00\WorkRegistry\Store;

use UnexpectedValueException;

/**
 * Normalizes Lua replies, which phpredis and predis return slightly differently.
 *
 * @internal
 */
final class Reply
{
    public static function int(mixed $reply): int
    {
        if (is_int($reply) || (is_string($reply) && is_numeric($reply))) {
            return (int) $reply;
        }

        throw new UnexpectedValueException('Unexpected reply from Redis script: '.get_debug_type($reply));
    }

    /**
     * @return array{0: int, 1: string}
     */
    public static function pair(mixed $reply): array
    {
        if (! is_array($reply) || ! array_key_exists(0, $reply)) {
            throw new UnexpectedValueException('Unexpected reply from Redis script: '.get_debug_type($reply));
        }

        $second = $reply[1] ?? '';

        return [self::int($reply[0]), is_string($second) ? $second : ''];
    }

    /**
     * The run hash returned as the third element of a finalizing reply, as a flat
     * HGETALL list: field, value, field, value...
     *
     * @return array<string, string>|null
     */
    public static function hash(mixed $reply): ?array
    {
        $flat = is_array($reply) ? ($reply[2] ?? null) : null;

        if (! is_array($flat) || $flat === []) {
            return null;
        }

        $hash = [];
        $values = array_values($flat);

        for ($i = 0; $i + 1 < count($values); $i += 2) {
            $field = $values[$i];
            $value = $values[$i + 1];

            if (is_scalar($field) && is_scalar($value)) {
                $hash[(string) $field] = (string) $value;
            }
        }

        return $hash;
    }
}
