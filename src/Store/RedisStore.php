<?php

declare(strict_types=1);

namespace Iany00\WorkRegistry\Store;

use Iany00\WorkRegistry\RunState;
use Iany00\WorkRegistry\RunStatus;
use Iany00\WorkRegistry\Unit;
use Iany00\WorkRegistry\UnitOutcome;
use Illuminate\Contracts\Redis\Factory as RedisFactory;
use Illuminate\Redis\Connections\Connection;
use Illuminate\Redis\Connections\PhpRedisConnection;
use Illuminate\Support\Carbon;

/**
 * @internal
 */
final class RedisStore implements Store
{
    public function __construct(
        private readonly RedisFactory $redis,
        private readonly ?string $connection,
        private readonly string $prefix,
        private readonly int $ttl,
        private readonly int $retain,
    ) {}

    public function create(string $runId, string $name, array $meta): void
    {
        $this->script('create', $runId, [$runId, $name, json_encode($meta, JSON_THROW_ON_ERROR), $this->now(), $this->ttl]);
    }

    public function attachCallback(string $runId, RunStatus $when, string $payload): ?bool
    {
        $result = Reply::int($this->script('attach_callback', $runId, [Schema::callbackField($when), $payload, $this->ttl]));

        return $result === -1 ? null : $result === 1;
    }

    public function register(string $runId, string $bucket, string $unitId): RegisterResult
    {
        $result = Reply::int($this->script('register', $runId, [Unit::member($bucket, $unitId), $bucket, $this->ttl]));

        return match ($result) {
            1 => RegisterResult::Registered,
            0 => RegisterResult::Duplicate,
            -1 => RegisterResult::RunMissing,
            -2 => RegisterResult::RunFinished,
            default => RegisterResult::RunCancelled,
        };
    }

    public function release(string $runId, string $bucket, string $unitId, UnitOutcome $outcome): Release
    {
        return Release::fromScript($this->script('release', $runId, [
            Unit::member($bucket, $unitId), $bucket, $outcome->value, $this->now(), $this->ttl, $this->retain,
        ]));
    }

    public function seal(string $runId): Release
    {
        // The seal is released like any unit (no bucket); 'sealed' tells release.lua to
        // record sealed_at instead of counting a completed or failed unit.
        return Release::fromScript($this->script('release', $runId, [
            Schema::SEAL, '', 'sealed', $this->now(), $this->ttl, $this->retain,
        ]));
    }

    public function cancel(string $runId): Cancellation
    {
        return Cancellation::fromScript($this->script('cancel', $runId, [$this->now(), $this->ttl, $this->retain]));
    }

    public function markProcessed(string $runId, string $bucket, string $objectId): ?bool
    {
        $result = Reply::int($this->script('mark_processed', $runId, [Unit::member($bucket, $objectId), $bucket, $this->ttl]));

        return $result === -1 ? null : $result === 1;
    }

    public function state(string $runId): ?RunState
    {
        $hash = $this->connection()->hgetall($this->keys($runId)[0]);

        return is_array($hash) && $hash !== [] ? RunState::fromHash($hash) : null;
    }

    public function isCancelled(string $runId): ?bool
    {
        $result = Reply::int($this->script('is_cancelled', $runId, []));

        return $result === -1 ? null : $result === 1;
    }

    public function markCallbackDispatched(string $runId): void
    {
        $this->script('mark_callback_dispatched', $runId, [$this->now()]);
    }

    public function pendingUnits(string $runId): array
    {
        $members = $this->connection()->smembers($this->keys($runId)[1]);
        $units = [];

        foreach (is_array($members) ? $members : [] as $member) {
            if ($member === Schema::SEAL) {
                continue;
            }

            [$bucket, $unitId] = Unit::split($member);
            $units[$bucket][] = $unitId;
        }

        ksort($units);

        return array_map(static function (array $ids): array {
            sort($ids);

            return $ids;
        }, $units);
    }

    public function purge(string $runId): void
    {
        $this->connection()->del(...$this->keys($runId));
    }

    /**
     * The three keys of a run. The `{runId}` hash tag keeps them in one Cluster slot.
     *
     * @return array{0: string, 1: string, 2: string}
     */
    public function keys(string $runId): array
    {
        $base = $this->prefix.'{'.$runId.'}:';

        return [$base.'run', $base.'units', $base.'processed'];
    }

    /**
     * @param list<string|int> $arguments
     */
    private function script(string $name, string $runId, array $arguments): mixed
    {
        $connection = $this->connection();
        $script = Scripts::get($name);
        $parameters = [...$this->keys($runId), ...$arguments];

        // phpredis' native eval() takes (script, args, numKeys): Laravel's PhpRedisConnection
        // adapts it. Predis already takes (script, numKeys, ...args).
        return $connection instanceof PhpRedisConnection
            ? $connection->eval($script, 3, ...$parameters)
            : $connection->command('eval', [$script, 3, ...$parameters]);
    }

    private function connection(): Connection
    {
        return $this->redis->connection($this->connection);
    }

    private function now(): int
    {
        return Carbon::now()->getTimestamp();
    }
}
