<?php

declare(strict_types=1);

namespace Iany00\WorkRegistry\Store;

/**
 * The three Redis keys of a run, in memory.
 *
 * @internal
 */
final class ArrayRun
{
    /** @var array<string, true> */
    public array $units = [Schema::SEAL => true];

    /** @var array<string, true> */
    public array $processed = [];

    /**
     * @param array<string, string|int> $hash
     */
    public function __construct(
        public array $hash,
    ) {}

    public function has(string $field): bool
    {
        return isset($this->hash[$field]);
    }

    public function increment(string $field, int $by = 1): int
    {
        $value = (int) ($this->hash[$field] ?? 0) + $by;
        $this->hash[$field] = $value;

        return $value;
    }
}
