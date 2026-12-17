<?php

declare(strict_types=1);

namespace Iany00\WorkRegistry;

enum RunStatus: string
{
    /** Accepting units; cannot finish until seal() is called. */
    case Running = 'running';

    /** No implicit root unit left: finishes as soon as the last unit is released. */
    case Sealed = 'sealed';

    case Completed = 'completed';

    case CompletedWithErrors = 'completed_with_errors';

    case Cancelled = 'cancelled';
}
