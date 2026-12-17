<?php

declare(strict_types=1);

namespace Iany00\WorkRegistry\Events;

final readonly class RunCancelled
{
    public function __construct(
        public string $runId,
    ) {}
}
