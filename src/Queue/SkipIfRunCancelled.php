<?php

declare(strict_types=1);

namespace Iany00\WorkRegistry\Queue;

use Closure;
use Iany00\WorkRegistry\Contracts\RunAware;
use Iany00\WorkRegistry\Registry;
use Illuminate\Container\Container;
use Illuminate\Support\Facades\Log;

/**
 * Job middleware: once the run is cancelled (or expired), its queued units finish
 * without doing their work, so the run drains quickly.
 */
final class SkipIfRunCancelled
{
    public function handle(object $job, Closure $next): mixed
    {
        if ($job instanceof RunAware && $job->runId() !== null) {
            $registry = Container::getInstance()->make(Registry::class);
            $cancelled = $registry->isCancelled($job->runId());

            if ($cancelled === null) {
                // Expired (TTL shorter than an outage?) or purged: nothing left to report to.
                Log::warning('Work registry: run ['.$job->runId().'] no longer exists; skipping ['.$job::class.']. Is work-registry.ttl long enough?');

                return null;
            }

            if ($cancelled) {
                return null;
            }
        }

        return $next($job);
    }
}
