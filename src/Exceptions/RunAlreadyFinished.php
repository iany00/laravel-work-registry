<?php

declare(strict_types=1);

namespace Iany00\WorkRegistry\Exceptions;

use LogicException;

/**
 * A unit was dispatched into a run that already finished. Inside the run this
 * cannot happen: a unit dispatches its children before it is released itself.
 */
final class RunAlreadyFinished extends LogicException implements WorkRegistryException
{
    public static function withId(string $runId): self
    {
        return new self("Work registry run [{$runId}] has already finished; it cannot accept new units.");
    }
}
