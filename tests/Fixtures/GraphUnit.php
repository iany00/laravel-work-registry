<?php

declare(strict_types=1);

namespace Iany00\WorkRegistry\Tests\Fixtures;

use Iany00\WorkRegistry\Contracts\TrackedUnit;
use Iany00\WorkRegistry\Tracked;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Queue\InteractsWithQueue;
use RuntimeException;

final class GraphUnit implements ShouldQueue, TrackedUnit
{
    use InteractsWithQueue;
    use Queueable;
    use Tracked;

    public int $tries = 2;

    public int $backoff = 0;

    public function __construct(
        public string $node,
    ) {}

    public function unitId(): string
    {
        return $this->node;
    }

    public function bucket(): string
    {
        return 'level-'.Graph::depth($this->node);
    }

    public function handle(): void
    {
        usleep(Graph::delayMicroseconds($this->node));

        if (Graph::doomed($this->node)) {
            throw new RuntimeException("Node {$this->node} always fails.");
        }

        foreach (Graph::children($this->node) as $child) {
            $this->run()->dispatch(new self($child));
        }

        foreach (Graph::objects($this->node) as $object) {
            $this->run()->markProcessed('objects', $object);
        }

        if (Graph::flaky($this->node) && $this->attempts() === 1) {
            throw new RuntimeException("Node {$this->node} fails on its first attempt.");
        }
    }
}
