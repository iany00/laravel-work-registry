<?php

declare(strict_types=1);

namespace Iany00\WorkRegistry\Tests\Fixtures;

use Iany00\WorkRegistry\Contracts\RunAware;
use Iany00\WorkRegistry\InteractsWithRun;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Support\Facades\Redis;

/**
 * Completion callback that leaves a trace in Redis, so tests (and other processes)
 * can count how many times it ran.
 */
final class RecordCompletion implements RunAware, ShouldQueue
{
    use InteractsWithRun;
    use Queueable;

    public function __construct(
        public string $label = 'complete',
    ) {}

    public function handle(): void
    {
        Redis::rpush('callbacks', "{$this->runId()}:{$this->label}");
    }

    /**
     * @return list<string>
     */
    public static function recorded(): array
    {
        /** @var list<string> */
        return Redis::lrange('callbacks', 0, -1);
    }
}
