<?php

declare(strict_types=1);

namespace Iany00\WorkRegistry\Events;

use Throwable;

final readonly class UnitFailed
{
    public function __construct(
        public string $runId,
        public string $bucket,
        public string $unitId,
        public ?Throwable $exception,
    ) {}
}
