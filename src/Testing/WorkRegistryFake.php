<?php

declare(strict_types=1);

namespace Iany00\WorkRegistry\Testing;

use Closure;
use Iany00\WorkRegistry\Contracts\TrackedUnit;
use Iany00\WorkRegistry\Registry;
use Iany00\WorkRegistry\RunState;
use Iany00\WorkRegistry\RunStatus;
use Iany00\WorkRegistry\Store\ArrayStore;
use Iany00\WorkRegistry\UnitOutcome;
use Illuminate\Contracts\Container\Container;
use LogicException;
use PHPUnit\Framework\Assert as PHPUnit;
use Throwable;

/**
 * In-memory registry for application tests. Units are recorded instead of being
 * pushed onto the queue; drain() runs them (and the units they discover) in
 * process, with the same registration and completion rules as Redis. Like
 * Bus::fake(), it calls handle() directly: job middleware does not run.
 */
class WorkRegistryFake extends Registry
{
    /** @var list<TrackedUnit> every unit dispatched, in order */
    private array $dispatched = [];

    /** @var list<TrackedUnit> units waiting for drain() */
    private array $queued = [];

    /** @var list<object> completion callbacks that would have been dispatched */
    private array $callbacks = [];

    private readonly ArrayStore $arrayStore;

    public function __construct(Container $container)
    {
        $this->arrayStore = new ArrayStore;

        parent::__construct($this->arrayStore, $container);
    }

    /**
     * Run every queued unit, including those discovered along the way, until none
     * is left. A unit that throws is released as failed (no retries).
     */
    public function drain(): static
    {
        while (($job = array_shift($this->queued)) !== null) {
            $runId = (string) $job->runId();

            $handle = [$job, 'handle'];

            if (! is_callable($handle)) {
                throw new LogicException('Unit ['.$job::class.'] has no handle() method.');
            }

            try {
                if ($this->isCancelled($runId) === false) {
                    $this->container->call($handle);
                }
            } catch (Throwable $e) {
                $this->completeUnit($runId, $job->bucket(), $job->unitId(), UnitOutcome::Failed, $e);

                continue;
            }

            $this->completeUnit($runId, $job->bucket(), $job->unitId(), UnitOutcome::Completed);
        }

        return $this;
    }

    /**
     * @return list<TrackedUnit>
     */
    public function dispatchedUnits(?string $bucket = null): array
    {
        return array_values(array_filter(
            $this->dispatched,
            static fn(TrackedUnit $job): bool => $bucket === null || $job->bucket() === $bucket,
        ));
    }

    public function assertStarted(string $name): void
    {
        PHPUnit::assertNotNull($this->findState($name, false), "No run named [{$name}] was started.");
    }

    /**
     * @param (Closure(TrackedUnit): bool)|null $callback
     */
    public function assertDispatchedUnit(string $bucket, string $unitId, ?Closure $callback = null): void
    {
        $matching = array_filter(
            $this->dispatchedUnits($bucket),
            static fn(TrackedUnit $job): bool => $job->unitId() === $unitId && ($callback === null || $callback($job)),
        );

        PHPUnit::assertNotEmpty($matching, "Unit [{$bucket}:{$unitId}] was not dispatched.");
    }

    public function assertNotDispatchedUnit(string $bucket, string $unitId): void
    {
        $matching = array_filter($this->dispatchedUnits($bucket), static fn(TrackedUnit $job): bool => $job->unitId() === $unitId);

        PHPUnit::assertEmpty($matching, "Unit [{$bucket}:{$unitId}] was dispatched.");
    }

    public function assertDispatchedUnitCount(int $count, ?string $bucket = null): void
    {
        PHPUnit::assertCount($count, $this->dispatchedUnits($bucket), 'Unexpected number of dispatched units'.($bucket === null ? '.' : " in bucket [{$bucket}]."));
    }

    public function assertSealed(?string $name = null): void
    {
        PHPUnit::assertTrue($this->findState($name)->isSealed(), 'The run was not sealed.');
    }

    public function assertCompleted(?string $name = null): void
    {
        $this->assertStatus(RunStatus::Completed, $name);
    }

    public function assertCompletedWithErrors(?string $name = null): void
    {
        $this->assertStatus(RunStatus::CompletedWithErrors, $name);
    }

    public function assertCancelled(?string $name = null): void
    {
        $this->assertStatus(RunStatus::Cancelled, $name);
    }

    public function assertProcessedCount(int $count, ?string $bucket = null, ?string $name = null): void
    {
        $state = $this->findState($name);

        PHPUnit::assertSame($count, $bucket === null ? $state->processed : ($state->processedByBucket[$bucket] ?? 0));
    }

    /**
     * @param class-string $class
     */
    public function assertCallbackDispatched(string $class): void
    {
        $matching = array_filter($this->callbacks, static fn(object $job): bool => $job instanceof $class);

        PHPUnit::assertCount(1, $matching, "Expected the [{$class}] callback to be dispatched exactly once, got ".count($matching).'.');
    }

    public function assertNoCallbackDispatched(): void
    {
        PHPUnit::assertSame([], $this->callbacks, 'A completion callback was dispatched.');
    }

    protected function push(TrackedUnit $job): void
    {
        $this->dispatched[] = $job;
        $this->queued[] = $job;
    }

    protected function dispatchCallback(object $job): void
    {
        $this->callbacks[] = $job;
    }

    private function assertStatus(RunStatus $expected, ?string $name): void
    {
        $actual = $this->findState($name)->status;

        PHPUnit::assertSame($expected, $actual, "Expected the run to be [{$expected->value}], it is [{$actual->value}].");
    }

    /**
     * @return ($required is true ? RunState : RunState|null)
     */
    private function findState(?string $name, bool $required = true): ?RunState
    {
        $states = array_values(array_filter(
            array_map(fn(string $id): ?RunState => $this->arrayStore->state($id), $this->arrayStore->runIds()),
            static fn(?RunState $state): bool => $state !== null && ($name === null || $state->name === $name),
        ));

        if (! $required) {
            return $states[0] ?? null;
        }

        PHPUnit::assertCount(1, $states, $name === null
            ? 'Expected exactly one run; pass its name to choose one.'
            : "Expected exactly one run named [{$name}].");

        return $states[0];
    }
}
