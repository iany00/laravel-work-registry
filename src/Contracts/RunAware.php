<?php

declare(strict_types=1);

namespace Iany00\WorkRegistry\Contracts;

/**
 * A job that knows which run it belongs to. Units implement it through the
 * Tracked trait; completion callbacks can opt in with InteractsWithRun.
 */
interface RunAware
{
    public function withinRun(string $runId): static;

    public function runId(): ?string;
}
