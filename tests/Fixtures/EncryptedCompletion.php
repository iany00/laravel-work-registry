<?php

declare(strict_types=1);

namespace Iany00\WorkRegistry\Tests\Fixtures;

use Iany00\WorkRegistry\Contracts\RunAware;
use Iany00\WorkRegistry\InteractsWithRun;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Support\Facades\Redis;

final class EncryptedCompletion implements RunAware, ShouldBeEncrypted, ShouldQueue
{
    use InteractsWithRun;
    use Queueable;

    public function handle(): void
    {
        Redis::rpush('callbacks', "{$this->runId()}:encrypted");
    }
}
