<?php

declare(strict_types=1);

namespace Iany00\WorkRegistry;

use Iany00\WorkRegistry\Contracts\RunAware;
use Iany00\WorkRegistry\Contracts\TrackedUnit;
use Iany00\WorkRegistry\Events\RunCancelled;
use Iany00\WorkRegistry\Events\RunFinished;
use Iany00\WorkRegistry\Events\RunStarted;
use Iany00\WorkRegistry\Events\UnitCompleted;
use Iany00\WorkRegistry\Events\UnitFailed;
use Iany00\WorkRegistry\Exceptions\RunAlreadyFinished;
use Iany00\WorkRegistry\Exceptions\RunAlreadySealed;
use Iany00\WorkRegistry\Exceptions\RunNotFound;
use Iany00\WorkRegistry\Store\RegisterResult;
use Iany00\WorkRegistry\Store\Release;
use Iany00\WorkRegistry\Store\Store;
use Illuminate\Contracts\Bus\Dispatcher as Bus;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Events\Dispatcher as Events;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * Entry point behind the WorkRegistry facade: the run lifecycle and its side
 * effects (events, the queue, the completion callback). State lives in the Store.
 */
class Registry
{
    private readonly CallbackCodec $callbacks;

    /**
     * The bus and the event dispatcher are resolved from the container when used,
     * not injected: Bus::fake() and Event::fake() swap them after this singleton
     * is built, and an injected instance would keep pointing at the real ones.
     */
    public function __construct(
        protected readonly Store $store,
        protected readonly Container $container,
        protected readonly bool $debug = false,
    ) {
        $this->callbacks = new CallbackCodec($container);
    }

    /**
     * @param array<string, mixed> $meta
     */
    public function start(string $name, array $meta = []): Run
    {
        $runId = strtolower((string) Str::ulid());

        $this->store->create($runId, $name, $meta);
        $this->events()->dispatch(new RunStarted($runId, $name, $meta));

        return $this->run($runId);
    }

    public function find(string $runId): ?Run
    {
        return $this->store->state($runId) === null ? null : $this->run($runId);
    }

    public function findOrFail(string $runId): Run
    {
        return $this->find($runId) ?? throw RunNotFound::withId($runId);
    }

    public function state(string $runId): ?RunState
    {
        return $this->store->state($runId);
    }

    /**
     * Whether the run was cancelled; null when it does not exist (anymore).
     */
    public function isCancelled(string $runId): ?bool
    {
        return $this->store->isCancelled($runId);
    }

    /**
     * A handle to a run, without checking that it exists (no I/O).
     */
    public function run(string $runId): Run
    {
        return new Run($this, $this->store, $runId);
    }

    /**
     * Register the unit, then push its job. Never the other way around: once the job
     * is on the queue it may finish at any moment, and an unregistered unit cannot
     * hold the run open.
     *
     * @internal use Run::dispatch()
     */
    public function dispatchUnit(string $runId, TrackedUnit $job): bool
    {
        $bucket = $job->bucket();
        $unitId = $job->unitId();

        switch ($this->store->register($runId, $bucket, $unitId)) {
            case RegisterResult::Registered:
                break;
            case RegisterResult::Duplicate:
                if ($this->debug) {
                    Log::warning("Work registry: unit [{$bucket}:{$unitId}] is already pending in run [{$runId}]; not dispatched again.");
                }

                return false;
            case RegisterResult::RunCancelled:
                return false;
            case RegisterResult::RunFinished:
                throw RunAlreadyFinished::withId($runId);
            case RegisterResult::RunMissing:
                throw RunNotFound::withId($runId);
        }

        $job->withinRun($runId);

        // If the push throws, the unit stays pending on purpose. The job may already
        // be on the queue (a JobQueued listener failed, the reply of a successful
        // push was lost...). Releasing it here could finish the run while that job
        // still runs; a pending unit is visible in `inspect` and can be released
        // with `work-registry:release`. Finishing early would be invisible.
        $this->push($job);

        return true;
    }

    /**
     * Called by the queue listener once a unit's job reached its final outcome.
     *
     * @internal
     */
    public function completeUnit(string $runId, string $bucket, string $unitId, UnitOutcome $outcome, ?Throwable $exception = null): void
    {
        // Releasing is idempotent (the unit has an identity), so a transient Redis
        // error can safely be retried: the job itself is already gone.
        $release = retry(3, fn(): Release => $this->store->release($runId, $bucket, $unitId, $outcome), 100);

        if (! $release->released) {
            return; // Duplicate delivery or already released: nothing to count.
        }

        try {
            $this->events()->dispatch($outcome === UnitOutcome::Failed
                ? new UnitFailed($runId, $bucket, $unitId, $exception)
                : new UnitCompleted($runId, $bucket, $unitId));
        } finally {
            // Application listeners must never be able to swallow the end of the run.
            $this->afterRelease($runId, $release);
        }
    }

    /**
     * Release a unit by hand, e.g. one whose job was lost. Used by `work-registry:release`.
     *
     * @return bool false when the unit was not pending
     */
    public function releaseUnit(string $runId, string $bucket, string $unitId, UnitOutcome $outcome = UnitOutcome::Completed): bool
    {
        $release = $this->store->release($runId, $bucket, $unitId, $outcome);
        $this->afterRelease($runId, $release);

        return $release->released;
    }

    /**
     * @internal use Run::seal()
     */
    public function seal(string $runId): void
    {
        $release = $this->store->seal($runId);

        if (! $release->released && $this->store->state($runId) === null) {
            throw RunNotFound::withId($runId);
        }

        $this->afterRelease($runId, $release);
    }

    /**
     * @internal use Run::cancel()
     */
    public function cancel(string $runId): void
    {
        $cancellation = $this->store->cancel($runId);

        if ($cancellation->runMissing) {
            throw RunNotFound::withId($runId);
        }

        try {
            if ($cancellation->cancelledNow) {
                $this->events()->dispatch(new RunCancelled($runId));
            }
        } finally {
            if ($cancellation->finalState !== null) {
                $this->finish($runId, $cancellation->finalState, null); // cancelled runs owe no callback
            }
        }
    }

    /**
     * @internal use Run::onComplete() / Run::onCompleteWithErrors()
     */
    public function attachCallback(string $runId, RunStatus $when, ShouldQueue $job): void
    {
        $stored = $this->store->attachCallback($runId, $when, $this->callbacks->encode($job));

        if ($stored === null) {
            throw RunNotFound::withId($runId);
        }

        if (! $stored) {
            throw RunAlreadySealed::withId($runId);
        }
    }

    protected function afterRelease(string $runId, Release $release): void
    {
        if ($release->finalState !== null) {
            $this->finish($runId, $release->finalState, $release->callback);
        }
    }

    /**
     * Runs in exactly one process per run: the one whose release drained it. The
     * state and the callback come from that same atomic step, so a purge or an
     * expiry right after finishing cannot make the callback disappear.
     */
    protected function finish(string $runId, RunState $state, ?string $callback): void
    {
        try {
            if ($callback !== null) {
                $job = $this->callbacks->decode($callback);

                if ($job instanceof RunAware) {
                    $job->withinRun($runId);
                }

                $this->dispatchCallback($job);
                $this->store->markCallbackDispatched($runId);
            }
        } finally {
            // Fired even if the callback could not be dispatched; the exception still surfaces.
            $this->events()->dispatch(new RunFinished($runId, $state->status, $state));
        }
    }

    /**
     * Push a unit's job onto its queue. Overridden by the fake to record it instead.
     */
    protected function push(TrackedUnit $job): void
    {
        $this->container->make(Bus::class)->dispatch($job);
    }

    /**
     * Queue a run's completion callback. Overridden by the fake to record it instead.
     */
    protected function dispatchCallback(object $job): void
    {
        $this->container->make(Bus::class)->dispatch($job);
    }

    protected function events(): Events
    {
        return $this->container->make(Events::class);
    }
}
