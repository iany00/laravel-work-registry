<?php

declare(strict_types=1);

namespace Iany00\WorkRegistry\Store;

use Iany00\WorkRegistry\RunStatus;
use InvalidArgumentException;

/**
 * Names shared by the stores and the Lua scripts (which keep their own copy in _lib.lua).
 *
 * @internal
 */
final class Schema
{
    /**
     * The implicit root unit every run starts with. seal() releases it through the
     * same release path as any unit, so "the orchestrator is done" and "the last
     * unit is done" are decided by one atomic script, in whichever order they happen.
     */
    public const string SEAL = '#seal';

    public static function callbackField(RunStatus $when): string
    {
        return match ($when) {
            RunStatus::Completed => 'on_complete',
            RunStatus::CompletedWithErrors => 'on_complete_with_errors',
            default => throw new InvalidArgumentException("Runs have no callback for [{$when->value}]."),
        };
    }

    /**
     * The serialized callback a run owes for its final status, read from its hash.
     *
     * @param array<array-key, mixed> $hash
     */
    public static function callbackFrom(array $hash, RunStatus $status): ?string
    {
        if ($status !== RunStatus::Completed && $status !== RunStatus::CompletedWithErrors) {
            return null;
        }

        $payload = $hash[self::callbackField($status)] ?? null;

        return is_string($payload) ? $payload : null;
    }
}
