<?php

declare(strict_types=1);

namespace Iany00\WorkRegistry\Exceptions;

use LogicException;

final class RunAlreadySealed extends LogicException implements WorkRegistryException
{
    public static function withId(string $runId): self
    {
        return new self("Work registry run [{$runId}] is sealed or cancelled: register completion callbacks before calling seal().");
    }
}
