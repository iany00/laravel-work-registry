<?php

declare(strict_types=1);

use Iany00\WorkRegistry\Store\RedisStore;
use Illuminate\Support\Facades\Redis;
use Symfony\Component\Process\Process;

/*
 | N processes release the last N units of a sealed run at the same instant.
 | Exactly one of them may conclude "the run is finished".
 */

/**
 * @return int how many contenders believed they finished the run
 */
function race(string $mode, int $contenders): int
{
    $runId = 'race-'.bin2hex(random_bytes(4));
    $store = new RedisStore(app('redis'), 'default', 'work-registry:', 600, 60);
    $store->create($runId, 'race', []);

    foreach (range(1, $contenders) as $i) {
        $store->register($runId, 'items', "u{$i}");
    }

    if ($mode === 'lua') {
        $store->seal($runId);
    }

    $processes = array_map(function (int $i) use ($mode, $runId) {
        $process = new Process([PHP_BINARY, '-d', 'error_reporting=E_ALL & ~E_DEPRECATED', __DIR__.'/bin/race-release.php', $mode, $runId, "u{$i}"]);
        $process->start();

        return $process;
    }, range(1, $contenders));

    while ((int) Redis::get("race:{$runId}:ready") < $contenders) {
        usleep(1000);
    }

    Redis::set("race:{$runId}:go", 1);

    $finalized = 0;

    foreach ($processes as $process) {
        $process->wait();
        expect($process->getErrorOutput())->toBe('');
        $finalized += $process->getOutput() === 'finalized' ? 1 : 0;
    }

    $store->purge($runId);

    return $finalized;
}

test('exactly one of 16 simultaneous releases finalizes the run, every time', function () {
    foreach (range(1, 15) as $round) {
        expect(race('lua', 16))->toBe(1, "Round {$round}");
    }
})->group('concurrency');

test('the naive remove-then-check version finalizes the same run several times', function () {
    $results = array_map(fn() => race('naive', 16), range(1, 5));

    // Several contenders saw "empty" in the same round: the notification is sent twice or more.
    expect(max($results))->toBeGreaterThan(1);
})->group('concurrency');
