<?php

declare(strict_types=1);

namespace Iany00\WorkRegistry;

/**
 * The final outcome of a unit: the only two ways it leaves the registry.
 */
enum UnitOutcome: string
{
    /** The job finished (JobProcessed, and not released back onto the queue). */
    case Completed = 'completed';

    /** The job failed for good (JobFailed: attempts exhausted, fail(), timeout...). */
    case Failed = 'failed';
}
