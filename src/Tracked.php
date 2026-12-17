<?php

declare(strict_types=1);

namespace Iany00\WorkRegistry;

use Iany00\WorkRegistry\Queue\SkipIfRunCancelled;

/**
 * Drop-in for jobs implementing TrackedUnit: gives them $this->run() and the
 * middleware that skips the work once the run is cancelled.
 *
 * If your job defines its own middleware(), merge ...$this->trackedMiddleware().
 *
 * @phpstan-require-implements \Iany00\WorkRegistry\Contracts\TrackedUnit
 */
trait Tracked
{
    use InteractsWithRun;

    /**
     * @return list<object>
     */
    public function middleware(): array
    {
        return $this->trackedMiddleware();
    }

    /**
     * @return list<object>
     */
    public function trackedMiddleware(): array
    {
        return [new SkipIfRunCancelled];
    }
}
