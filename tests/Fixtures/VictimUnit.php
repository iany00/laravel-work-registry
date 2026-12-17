<?php

declare(strict_types=1);

namespace Iany00\WorkRegistry\Tests\Fixtures;

use Iany00\WorkRegistry\Contracts\TrackedUnit;
use Iany00\WorkRegistry\Tracked;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Redis;

/**
 * A unit whose worker gets SIGKILLed in the middle of handle() on its first
 * attempt: it announces its worker's pid, then waits to be killed.
 */
final class VictimUnit implements ShouldQueue, TrackedUnit
{
    use InteractsWithQueue;
    use Queueable;
    use Tracked;

    public function unitId(): string
    {
        return 'victim';
    }

    public function bucket(): string
    {
        return 'chaos';
    }

    public function handle(): void
    {
        Redis::rpush('victim-attempts', (string) $this->attempts());
        $this->run()->markProcessed('chaos', 'victim-object');

        if ($this->attempts() === 1) {
            Redis::set('victim-pid', (string) getmypid());
            sleep(5); // killed long before this returns
        }
    }
}
