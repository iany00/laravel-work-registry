<?php

declare(strict_types=1);

namespace Iany00\WorkRegistry\Events;

final readonly class RunStarted
{
    /**
     * @param array<string, mixed> $meta
     */
    public function __construct(
        public string $runId,
        public string $name,
        public array $meta,
    ) {}
}
