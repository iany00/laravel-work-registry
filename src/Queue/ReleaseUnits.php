<?php

declare(strict_types=1);

namespace Iany00\WorkRegistry\Queue;

use Iany00\WorkRegistry\Registry;
use Iany00\WorkRegistry\UnitOutcome;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Queue\Job;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Queue\Events\JobProcessed;
use Throwable;

/**
 * Releases a unit on its job's FINAL outcome only. Queue events, not try/finally
 * in the job: a retry or release() must keep the unit pending, and only the
 * worker knows whether this attempt was the last one.
 *
 * @internal
 */
final class ReleaseUnits
{
    public function __construct(
        private readonly Container $container,
    ) {}

    public function processed(JobProcessed $event): void
    {
        // Released back onto the queue (release(), rate limits): still pending.
        // Failed: JobFailed has already released it.
        if ($event->job->isReleased() || $event->job->hasFailed()) {
            return;
        }

        $this->release($event->job, UnitOutcome::Completed);
    }

    public function failed(JobFailed $event): void
    {
        $this->release($event->job, UnitOutcome::Failed, $event->exception);
    }

    private function release(Job $job, UnitOutcome $outcome, ?Throwable $exception = null): void
    {
        $tag = PayloadTag::read($job->payload());

        if ($tag === null) {
            return;
        }

        $this->container->make(Registry::class)->completeUnit($tag['run'], $tag['bucket'], $tag['unit'], $outcome, $exception);
    }
}
