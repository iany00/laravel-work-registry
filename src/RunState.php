<?php

declare(strict_types=1);

namespace Iany00\WorkRegistry;

use Iany00\WorkRegistry\Store\Schema;
use Illuminate\Support\Carbon;

/**
 * An immutable snapshot of a run, read in one round trip.
 */
final readonly class RunState
{
    /**
     * @param array<string, mixed> $meta
     * @param array<string, int> $pendingByBucket
     * @param array<string, int> $processedByBucket
     */
    public function __construct(
        public string $id,
        public string $name,
        public array $meta,
        public RunStatus $status,
        public Carbon $createdAt,
        public ?Carbon $sealedAt,
        public ?Carbon $cancelledAt,
        public ?Carbon $finishedAt,
        public int $registered,
        public int $completed,
        public int $failed,
        public int $processed,
        public array $pendingByBucket,
        public array $processedByBucket,
        public ?Carbon $callbackDispatchedAt = null,
        /** @var list<RunStatus> statuses for which a completion callback is attached */
        private array $callbacksAttached = [],
    ) {}

    /**
     * Build a snapshot from the run hash as stored in Redis.
     *
     * @param array<array-key, mixed> $hash
     */
    public static function fromHash(array $hash): self
    {
        $pending = [];
        $processed = [];

        foreach ($hash as $field => $value) {
            $field = (string) $field;

            if (str_starts_with($field, 'pending:')) {
                $pending[substr($field, 8)] = self::int($value);
            } elseif (str_starts_with($field, 'processed:')) {
                $processed[substr($field, 10)] = self::int($value);
            }
        }

        ksort($pending);
        ksort($processed);

        $meta = [];

        foreach ((array) json_decode(self::string($hash['meta'] ?? null) ?? '[]', true) as $key => $value) {
            $meta[(string) $key] = $value;
        }

        return new self(
            id: self::string($hash['id'] ?? null) ?? '',
            name: self::string($hash['name'] ?? null) ?? '',
            meta: $meta,
            status: RunStatus::tryFrom(self::string($hash['status'] ?? null) ?? '') ?? RunStatus::Running,
            createdAt: self::time($hash['created_at'] ?? null) ?? Carbon::createFromTimestamp(0),
            sealedAt: self::time($hash['sealed_at'] ?? null),
            cancelledAt: self::time($hash['cancelled_at'] ?? null),
            finishedAt: self::time($hash['finalized_at'] ?? null),
            registered: self::int($hash['registered'] ?? 0),
            completed: self::int($hash['completed'] ?? 0),
            failed: self::int($hash['failed'] ?? 0),
            processed: self::int($hash['processed'] ?? 0),
            pendingByBucket: $pending,
            processedByBucket: $processed,
            callbackDispatchedAt: self::time($hash['callback_dispatched_at'] ?? null),
            callbacksAttached: array_values(array_filter(
                [RunStatus::Completed, RunStatus::CompletedWithErrors],
                static fn(RunStatus $when): bool => isset($hash[Schema::callbackField($when)]),
            )),
        );
    }

    /** Units registered but not yet released (the implicit seal unit is not counted). */
    public function pending(): int
    {
        return array_sum($this->pendingByBucket);
    }

    public function isFinished(): bool
    {
        return $this->finishedAt !== null;
    }

    public function hasCallbackFor(RunStatus $status): bool
    {
        return in_array($status, $this->callbacksAttached, true);
    }

    /**
     * True when the run finished owing a callback that never reached the queue
     * (the finishing process crashed, or dispatching it failed).
     */
    public function callbackMissing(): bool
    {
        return $this->isFinished() && $this->hasCallbackFor($this->status) && $this->callbackDispatchedAt === null;
    }

    public function isCancelled(): bool
    {
        return $this->cancelledAt !== null;
    }

    public function isSealed(): bool
    {
        return $this->sealedAt !== null;
    }

    /**
     * @return array{processed: int, pending: array<string, int>, completed: int, failed: int}
     */
    public function progress(): array
    {
        return [
            'processed' => $this->processed,
            'pending' => $this->pendingByBucket,
            'completed' => $this->completed,
            'failed' => $this->failed,
        ];
    }

    private static function int(mixed $value): int
    {
        return is_numeric($value) ? (int) $value : 0;
    }

    private static function string(mixed $value): ?string
    {
        return is_string($value) || is_int($value) ? (string) $value : null;
    }

    private static function time(mixed $value): ?Carbon
    {
        return is_numeric($value) ? Carbon::createFromTimestamp((int) $value) : null;
    }
}
