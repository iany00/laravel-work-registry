<?php

declare(strict_types=1);

namespace Iany00\WorkRegistry;

use Iany00\WorkRegistry\Contracts\TrackedUnit;
use Iany00\WorkRegistry\Exceptions\RunNotFound;
use Iany00\WorkRegistry\Store\Store;
use Illuminate\Contracts\Queue\ShouldQueue;

/**
 * A handle to one run. It holds only the id: every read goes to the store, so
 * the same handle works in the orchestrator, in any worker and in callbacks.
 *
 * Operations with side effects (events, the queue, callbacks) go through the
 * Registry; plain reads and markProcessed() go straight to the Store.
 */
final class Run
{
    public function __construct(
        private readonly Registry $registry,
        private readonly Store $store,
        private readonly string $id,
    ) {}

    public function id(): string
    {
        return $this->id;
    }

    /**
     * Dispatch the job run once the run is finished and no unit failed.
     */
    public function onComplete(ShouldQueue $job): self
    {
        $this->registry->attachCallback($this->id, RunStatus::Completed, $job);

        return $this;
    }

    /**
     * Dispatch the job once the run is finished and at least one unit failed.
     */
    public function onCompleteWithErrors(ShouldQueue $job): self
    {
        $this->registry->attachCallback($this->id, RunStatus::CompletedWithErrors, $job);

        return $this;
    }

    /**
     * Register the unit, then push the job onto the queue.
     *
     * @return bool false when the same unit is already pending, or the run was cancelled
     */
    public function dispatch(TrackedUnit $job): bool
    {
        return $this->registry->dispatchUnit($this->id, $job);
    }

    /**
     * Declare that the orchestrator has dispatched everything it knows about.
     * Until then the run cannot finish, however fast the first units complete.
     */
    public function seal(): self
    {
        $this->registry->seal($this->id);

        return $this;
    }

    /**
     * Stop accepting units; queued units skip their work. The run finishes as
     * `cancelled` once in-flight units drain (no completion callbacks).
     */
    public function cancel(): self
    {
        $this->registry->cancel($this->id);

        return $this;
    }

    /**
     * Count an object once per run.
     *
     * @return bool true the first time this object is seen, false on retries and duplicates
     */
    public function markProcessed(string $bucket, string|int $objectId): bool
    {
        return $this->store->markProcessed($this->id, $bucket, (string) $objectId)
            ?? throw RunNotFound::withId($this->id);
    }

    public function state(): RunState
    {
        return $this->store->state($this->id) ?? throw RunNotFound::withId($this->id);
    }

    public function status(): RunStatus
    {
        return $this->state()->status;
    }

    public function name(): string
    {
        return $this->state()->name;
    }

    /**
     * @return array<string, mixed>
     */
    public function meta(): array
    {
        return $this->state()->meta;
    }

    /**
     * @return array{processed: int, pending: array<string, int>, completed: int, failed: int}
     */
    public function progress(): array
    {
        return $this->state()->progress();
    }

    public function isCancelled(): bool
    {
        return $this->state()->isCancelled();
    }

    public function isFinished(): bool
    {
        return $this->state()->isFinished();
    }

    public function exists(): bool
    {
        return $this->store->state($this->id) !== null;
    }

    /**
     * The exact list of units still pending, grouped by bucket.
     *
     * @return array<string, list<string>>
     */
    public function pendingUnits(): array
    {
        return $this->store->pendingUnits($this->id);
    }

    /**
     * Delete every key of the run now instead of waiting for its TTL.
     */
    public function purge(): void
    {
        $this->store->purge($this->id);
    }
}
