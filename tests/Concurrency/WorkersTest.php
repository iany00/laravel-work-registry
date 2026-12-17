<?php

declare(strict_types=1);

use Iany00\WorkRegistry\Facades\WorkRegistry;
use Iany00\WorkRegistry\Run;
use Iany00\WorkRegistry\RunStatus;
use Iany00\WorkRegistry\Tests\Fixtures\Graph;
use Iany00\WorkRegistry\Tests\Fixtures\GraphUnit;
use Iany00\WorkRegistry\Tests\Fixtures\RecordCompletion;
use Iany00\WorkRegistry\Tests\Fixtures\VictimUnit;
use Iany00\WorkRegistry\Tests\TestCase;
use Illuminate\Support\Facades\Redis;
use Symfony\Component\Process\Process;

/*
 | The test the README talks about: 8 real `queue:work` processes, ~500 units
 | discovered on the fly, random delays, ~5% permanent failures, ~10% of leaves
 | retried. The completion callback must run exactly once and every counter must
 | match the deterministic expectation.
 */

const WORKERS = 8;

/**
 * Run the graph on real workers. With $chaos, a VictimUnit is dispatched too and
 * the worker running it is SIGKILLed inside handle(): its job is redelivered by
 * the queue after `retry_after` (3 s) to another worker.
 *
 * @return array{0: Run, 1: list<Process>}
 */
function runGraphOnWorkers(bool $chaos = false): array
{
    $retryAfter = $chaos ? 3 : 90;

    // Workers start first, so they compete while the orchestrator is still dispatching.
    $workers = array_map(function () use ($retryAfter) {
        $worker = new Process(
            [PHP_BINARY, '-d', 'error_reporting=E_ALL & ~E_DEPRECATED', 'vendor/bin/testbench', 'queue:work', 'redis',
                '--sleep=0', '--tries=2', '--backoff=0', '--timeout=0', '--quiet'],
            dirname(__DIR__, 2),
            ['LOG_CHANNEL' => 'null', 'REDIS_QUEUE_RETRY_AFTER' => (string) $retryAfter],
            timeout: 300,
        );
        $worker->start();

        return $worker;
    }, range(1, WORKERS));

    try {
        $run = WorkRegistry::start('graph-import', ['seed' => Graph::seed()])
            ->onComplete(new RecordCompletion('complete'))
            ->onCompleteWithErrors(new RecordCompletion('partial'));

        if ($chaos) {
            $run->dispatch(new VictimUnit);
        }

        foreach (Graph::roots() as $root) {
            $run->dispatch(new GraphUnit($root));
        }

        $run->seal();

        if ($chaos) {
            $killDeadline = microtime(true) + 30;

            while (! Redis::exists('victim-pid') && microtime(true) < $killDeadline) {
                usleep(10_000);
            }

            // SIGKILL: no shutdown handler, no JobFailed, no JobProcessed. Only the queue's
            // redelivery can bring this unit back.
            posix_kill((int) Redis::get('victim-pid'), 9);
        }

        $deadline = microtime(true) + (float) (getenv('WR_DEADLINE') ?: 120);

        while (RecordCompletion::recorded() === [] && microtime(true) < $deadline) {
            usleep(50_000);
        }

        usleep(1_000_000); // leave room for a (wrong) second callback to show up
    } finally {
        foreach ($workers as $worker) {
            $worker->stop(10);
        }
    }

    return [$run, $workers];
}

function assertNoKeysLeft(Run $run): void
{
    $run->purge();

    $left = Redis::connection()->eval("return redis.call('KEYS', ARGV[1])", 0, TestCase::prefix()."work-registry:{{$run->id()}}:*");

    expect($left)->toBe([]);
}

test('8 workers, ~500 discovered units: completion is exactly-once and counts are exact', function () {
    $expected = Graph::expected();

    [$run, $workers] = runGraphOnWorkers();

    foreach ($workers as $worker) {
        expect($worker->getErrorOutput())->toBe('');
    }

    $state = $run->state();

    expect(RecordCompletion::recorded())->toBe(["{$run->id()}:".($expected['failed'] > 0 ? 'partial' : 'complete')])
        ->and($state->status)->toBe($expected['failed'] > 0 ? RunStatus::CompletedWithErrors : RunStatus::Completed)
        ->and($state->registered)->toBe($expected['units'])
        ->and($state->completed)->toBe($expected['completed'])
        ->and($state->failed)->toBe($expected['failed'])
        ->and($state->processed)->toBe($expected['processed'])
        ->and($state->pending())->toBe(0)
        ->and($state->callbackMissing())->toBeFalse()
        ->and($run->pendingUnits())->toBe([]);

    assertNoKeysLeft($run);
})->group('concurrency');

test('a worker SIGKILLed inside a job: the unit is redelivered, the run finishes exactly once', function () {
    $expected = Graph::expected();

    [$run] = runGraphOnWorkers(chaos: true);

    $state = $run->state();

    expect(Redis::exists('victim-pid'))->toBe(1)
        ->and(Redis::lrange('victim-attempts', 0, -1))->toBe(['1', '2']) // killed, then redelivered
        ->and(RecordCompletion::recorded())->toBe(["{$run->id()}:partial"])
        ->and($state->registered)->toBe($expected['units'] + 1)
        ->and($state->completed)->toBe($expected['completed'] + 1)
        ->and($state->failed)->toBe($expected['failed'])
        ->and($state->processed)->toBe($expected['processed'] + 1) // victim-object, counted once
        ->and($state->pending())->toBe(0);

    assertNoKeysLeft($run);
})->group('concurrency');
