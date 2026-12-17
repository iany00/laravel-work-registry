<?php

declare(strict_types=1);

namespace Iany00\WorkRegistry\Store;

use Iany00\WorkRegistry\RunState;
use Iany00\WorkRegistry\RunStatus;
use Iany00\WorkRegistry\UnitOutcome;

/**
 * Every write is a single atomic operation. RedisStore implements each one as a
 * Lua script; ArrayStore mirrors the same semantics in memory for fakes.
 *
 * @internal
 */
interface Store
{
    /**
     * @param array<string, mixed> $meta
     */
    public function create(string $runId, string $name, array $meta): void;

    /**
     * @return bool|null false when the run was already sealed, null when it does not exist
     */
    public function attachCallback(string $runId, RunStatus $when, string $payload): ?bool;

    public function register(string $runId, string $bucket, string $unitId): RegisterResult;

    public function release(string $runId, string $bucket, string $unitId, UnitOutcome $outcome): Release;

    public function seal(string $runId): Release;

    public function cancel(string $runId): Cancellation;

    /**
     * @return bool|null true the first time, false afterwards, null when the run does not exist
     */
    public function markProcessed(string $runId, string $bucket, string $objectId): ?bool;

    public function state(string $runId): ?RunState;

    /**
     * @return bool|null null when the run does not exist
     */
    public function isCancelled(string $runId): ?bool;

    public function markCallbackDispatched(string $runId): void;

    /**
     * @return array<string, list<string>> pending unit ids grouped by bucket
     */
    public function pendingUnits(string $runId): array;

    public function purge(string $runId): void;
}
