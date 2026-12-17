<?php

declare(strict_types=1);

namespace Iany00\WorkRegistry\Store;

/**
 * @internal
 */
enum RegisterResult
{
    case Registered;

    /** The same unit is already pending: its job is not pushed a second time. */
    case Duplicate;

    case RunMissing;

    case RunFinished;

    case RunCancelled;
}
