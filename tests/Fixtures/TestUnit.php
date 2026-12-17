<?php

declare(strict_types=1);

namespace Iany00\WorkRegistry\Tests\Fixtures;

use Iany00\WorkRegistry\Contracts\TrackedUnit;
use Iany00\WorkRegistry\Tracked;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Redis;
use RuntimeException;

/**
 * A configurable unit: discovers children, marks objects, and misbehaves on demand.
 */
final class TestUnit implements ShouldQueue, TrackedUnit
{
    use InteractsWithQueue;
    use Queueable;
    use Tracked;

    public int $tries = 3;

    public int $backoff = 0;

    /**
     * @param list<TestUnit> $children dispatched from handle(), i.e. discovered while running
     * @param list<string|int> $objects marked as processed
     * @param 'ok'|'fail'|'flaky'|'release'|'cancel' $behaviour
     */
    public function __construct(
        public string $id,
        public string $bucketName = 'items',
        public array $children = [],
        public array $objects = [],
        public string $behaviour = 'ok',
    ) {}

    public function unitId(): string
    {
        return $this->id;
    }

    public function bucket(): string
    {
        return $this->bucketName;
    }

    public function handle(): void
    {
        Redis::rpush('executions', "{$this->bucketName}:{$this->id}");

        if ($this->behaviour === 'fail') {
            throw new RuntimeException("Unit {$this->id} always fails.");
        }

        if ($this->behaviour === 'release' && $this->attempts() === 1) {
            $this->release(0);

            return;
        }

        if ($this->behaviour === 'cancel') {
            $this->run()->cancel();
        }

        // Children first: they must be registered while this unit still holds the run open.
        foreach ($this->children as $child) {
            $this->run()->dispatch($child);
        }

        foreach ($this->objects as $object) {
            $this->run()->markProcessed($this->bucketName, $object);
        }

        if ($this->behaviour === 'flaky' && $this->attempts() === 1) {
            throw new RuntimeException("Unit {$this->id} fails on its first attempt.");
        }
    }

    /**
     * @return list<string>
     */
    public static function executions(): array
    {
        /** @var list<string> */
        return Redis::lrange('executions', 0, -1);
    }
}
