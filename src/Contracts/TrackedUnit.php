<?php

declare(strict_types=1);

namespace Iany00\WorkRegistry\Contracts;

use Illuminate\Contracts\Queue\ShouldQueue;

/**
 * A queued job that represents one identifiable unit of work inside a run.
 * Units must be queued: only queue workers report a job's final outcome.
 */
interface TrackedUnit extends RunAware, ShouldQueue
{
    /** Stable identity inside the bucket, e.g. "store-501:page-2". Same id = same unit. */
    public function unitId(): string;

    /** Category used for progress reporting, e.g. "products". */
    public function bucket(): string;
}
