<?php

declare(strict_types=1);

namespace Iany00\WorkRegistry\Exceptions;

use RuntimeException;

final class RunNotFound extends RuntimeException implements WorkRegistryException
{
    public static function withId(string $runId): self
    {
        return new self("Work registry run [{$runId}] does not exist or has expired (see work-registry.ttl).");
    }
}
