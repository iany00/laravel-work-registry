<?php

declare(strict_types=1);

namespace Iany00\WorkRegistry\Exceptions;

use LogicException;

final class NotInRun extends LogicException implements WorkRegistryException
{
    public static function forJob(object $job): self
    {
        return new self('Job ['.$job::class.'] is not part of a run: dispatch it with $run->dispatch($job).');
    }
}
