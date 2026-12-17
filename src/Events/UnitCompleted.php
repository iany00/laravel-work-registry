<?php

declare(strict_types=1);

namespace Iany00\WorkRegistry\Events;

final readonly class UnitCompleted
{
    public function __construct(
        public string $runId,
        public string $bucket,
        public string $unitId,
    ) {}
}
