<?php

declare(strict_types=1);

namespace Iany00\WorkRegistry\Exceptions;

use RuntimeException;

final class CallbackNotRestorable extends RuntimeException implements WorkRegistryException
{
    public static function make(): self
    {
        return new self('The completion callback of the run could not be unserialized.');
    }
}
