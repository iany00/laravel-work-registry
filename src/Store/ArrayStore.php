<?php

declare(strict_types=1);

namespace Iany00\WorkRegistry\Store;

use Iany00\WorkRegistry\RunState;
use Iany00\WorkRegistry\RunStatus;
use Iany00\WorkRegistry\Unit;
use Iany00\WorkRegistry\UnitOutcome;
use Illuminate\Support\Carbon;

/**
 * In-memory mirror of the Lua scripts, used by WorkRegistry::fake(). PHP is single
 * threaded, so every method is trivially atomic. The same contract tests run
 * against this store and against Redis.
 *
 * @internal
 */
final class ArrayStore implements Store
{
    /** @var array<string, ArrayRun> */
    private array $runs = [];

    public function create(string $runId, string $name, array $meta): void
    {
        $this->runs[$runId] ??= new ArrayRun([
            'id' => $runId, 'name' => $name, 'meta' => json_encode($meta, JSON_THROW_ON_ERROR),
            'status' => RunStatus::Running->value, 'created_at' => $this->now(),
            'pending' => 1, 'registered' => 0, 'completed' => 0, 'failed' => 0, 'processed' => 0,
        ]);
    }

    public function attachCallback(string $runId, RunStatus $when, string $payload): ?bool
    {
        $run = $this->runs[$runId] ?? null;

        if ($run === null) {
            return null;
        }

        if ($run->hash['status'] !== RunStatus::Running->value) {
            return false;
        }

        $run->hash[Schema::callbackField($when)] = $payload;

        return true;
    }

    public function register(string $runId, string $bucket, string $unitId): RegisterResult
    {
        $member = Unit::member($bucket, $unitId);
        $run = $this->runs[$runId] ?? null;

        return match (true) {
            $run === null => RegisterResult::RunMissing,
            $run->has('finalized_at') => RegisterResult::RunFinished,
            $run->has('cancelled_at') => RegisterResult::RunCancelled,
            isset($run->units[$member]) => RegisterResult::Duplicate,
            default => $this->add($run, $member, $bucket),
        };
    }

    public function release(string $runId, string $bucket, string $unitId, UnitOutcome $outcome): Release
    {
        $member = Unit::member($bucket, $unitId);
        $run = $this->runs[$runId] ?? null;

        if ($run === null || ! isset($run->units[$member])) {
            return new Release(false);
        }

        unset($run->units[$member]);
        $run->increment('pending:'.$bucket, -1);
        $run->increment($outcome->value);

        return $this->afterRelease($run);
    }

    public function seal(string $runId): Release
    {
        $run = $this->runs[$runId] ?? null;

        if ($run === null || ! isset($run->units[Schema::SEAL])) {
            return new Release(false);
        }

        unset($run->units[Schema::SEAL]);
        $run->hash['sealed_at'] = $this->now();

        if ($run->hash['status'] === RunStatus::Running->value) {
            $run->hash['status'] = RunStatus::Sealed->value;
        }

        return $this->afterRelease($run);
    }

    public function cancel(string $runId): Cancellation
    {
        $run = $this->runs[$runId] ?? null;

        if ($run === null) {
            return new Cancellation(true, false);
        }

        if ($run->has('finalized_at')) {
            return new Cancellation(false, false);
        }

        $first = ! $run->has('cancelled_at');
        $run->hash['cancelled_at'] ??= $this->now();
        $run->hash['status'] = RunStatus::Cancelled->value;

        if (! isset($run->units[Schema::SEAL])) {
            return new Cancellation(false, $first);
        }

        unset($run->units[Schema::SEAL]);
        $run->hash['sealed_at'] = $this->now();
        $release = $this->afterRelease($run);

        return new Cancellation(false, $first, $release->finalStatus, $release->finalState);
    }

    public function markProcessed(string $runId, string $bucket, string $objectId): ?bool
    {
        $member = Unit::member($bucket, $objectId);
        $run = $this->runs[$runId] ?? null;

        if ($run === null) {
            return null;
        }

        if ($run->has('finalized_at') || isset($run->processed[$member])) {
            return false;
        }

        $run->processed[$member] = true;
        $run->increment('processed');
        $run->increment('processed:'.$bucket);

        return true;
    }

    public function state(string $runId): ?RunState
    {
        return isset($this->runs[$runId]) ? RunState::fromHash($this->runs[$runId]->hash) : null;
    }

    public function isCancelled(string $runId): ?bool
    {
        return isset($this->runs[$runId]) ? $this->runs[$runId]->has('cancelled_at') : null;
    }

    public function markCallbackDispatched(string $runId): void
    {
        if (isset($this->runs[$runId])) {
            $this->runs[$runId]->hash['callback_dispatched_at'] = $this->now();
        }
    }

    public function pendingUnits(string $runId): array
    {
        $units = [];

        foreach (array_keys($this->runs[$runId]->units ?? []) as $member) {
            if ($member !== Schema::SEAL) {
                [$bucket, $unitId] = Unit::split($member);
                $units[$bucket][] = $unitId;
            }
        }

        ksort($units);

        return array_map(static function (array $ids): array {
            sort($ids);

            return $ids;
        }, $units);
    }

    public function purge(string $runId): void
    {
        unset($this->runs[$runId]);
    }

    /**
     * @return list<string>
     */
    public function runIds(): array
    {
        return array_keys($this->runs);
    }

    private function add(ArrayRun $run, string $member, string $bucket): RegisterResult
    {
        $run->units[$member] = true;
        $run->increment('pending');
        $run->increment('registered');
        $run->increment('pending:'.$bucket);

        return RegisterResult::Registered;
    }

    private function afterRelease(ArrayRun $run): Release
    {
        if ($run->increment('pending', -1) > 0 || $run->has('finalized_at')) {
            return new Release(true);
        }

        $run->hash['finalized_at'] = $this->now();
        $status = match (true) {
            $run->has('cancelled_at') => RunStatus::Cancelled,
            (int) $run->hash['failed'] > 0 => RunStatus::CompletedWithErrors,
            default => RunStatus::Completed,
        };
        $run->hash['status'] = $status->value;

        return new Release(true, $status, RunState::fromHash($run->hash), Schema::callbackFrom($run->hash, $status));
    }

    private function now(): int
    {
        return Carbon::now()->getTimestamp();
    }
}
