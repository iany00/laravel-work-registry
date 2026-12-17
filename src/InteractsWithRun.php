<?php

declare(strict_types=1);

namespace Iany00\WorkRegistry;

use Iany00\WorkRegistry\Exceptions\NotInRun;
use Illuminate\Container\Container;

/**
 * @phpstan-require-implements \Iany00\WorkRegistry\Contracts\RunAware
 */
trait InteractsWithRun
{
    /** Serialized with the job; that is how a worker finds the run again. */
    public ?string $workRegistryRunId = null;

    public function withinRun(string $runId): static
    {
        $this->workRegistryRunId = $runId;

        return $this;
    }

    public function runId(): ?string
    {
        return $this->workRegistryRunId;
    }

    public function run(): Run
    {
        if ($this->workRegistryRunId === null) {
            throw NotInRun::forJob($this);
        }

        return Container::getInstance()->make(Registry::class)->run($this->workRegistryRunId);
    }
}
