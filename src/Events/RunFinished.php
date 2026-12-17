<?php

declare(strict_types=1);

namespace Iany00\WorkRegistry\Events;

use Iany00\WorkRegistry\RunState;
use Iany00\WorkRegistry\RunStatus;

/**
 * Fired once per run, by the process whose release drained it. The status is
 * completed, completed_with_errors or cancelled.
 */
final readonly class RunFinished
{
    public function __construct(
        public string $runId,
        public RunStatus $status,
        public RunState $state,
    ) {}
}
