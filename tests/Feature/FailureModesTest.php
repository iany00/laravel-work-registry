<?php

declare(strict_types=1);

use Iany00\WorkRegistry\Events\RunFinished;
use Iany00\WorkRegistry\Events\UnitCompleted;
use Iany00\WorkRegistry\Facades\WorkRegistry;
use Iany00\WorkRegistry\RunStatus;
use Iany00\WorkRegistry\Tests\Fixtures\RecordCompletion;
use Iany00\WorkRegistry\Tests\Fixtures\TestUnit;
use Illuminate\Queue\Events\JobQueued;
use Illuminate\Support\Facades\Event;

/*
 | What happens around the atomic core when application code misbehaves:
 | a throwing event listener, a push whose outcome is unknown.
 */

test('a throwing unit event listener cannot swallow the completion of the run', function () {
    $completed = 0;
    Event::listen(UnitCompleted::class, fn() => throw new RuntimeException('broadcaster is down'));
    Event::listen(RunFinished::class, function () use (&$completed) {
        $completed++;
    });

    $run = WorkRegistry::start('import')->onComplete(new RecordCompletion);
    $run->dispatch(new TestUnit('last'));
    $run->seal();

    $this->work();

    expect($run->status())->toBe(RunStatus::Completed)
        ->and($completed)->toBe(1)
        ->and(RecordCompletion::recorded())->toBe(["{$run->id()}:complete"]);
});

test('a throwing RunFinished listener cannot swallow the callback', function () {
    Event::listen(RunFinished::class, fn() => throw new RuntimeException('history table is locked'));

    $run = WorkRegistry::start('import')->onComplete(new RecordCompletion);
    $run->dispatch(new TestUnit('a'));
    $run->seal();

    $this->work();

    expect(RecordCompletion::recorded())->toBe(["{$run->id()}:complete"]);
});

test('when the push fails after the job reached the queue, the run does not finish early', function () {
    $throwOnce = true;
    Event::listen(JobQueued::class, function () use (&$throwOnce) {
        if ($throwOnce) {
            $throwOnce = false;

            throw new RuntimeException('listener failed after the push');
        }
    });

    $run = WorkRegistry::start('import')->onComplete(new RecordCompletion);

    expect(fn() => $run->dispatch(new TestUnit('a')))->toThrow(RuntimeException::class);

    $run->seal();

    // The job IS on the queue: the unit must still hold the run open.
    expect($run->status())->toBe(RunStatus::Sealed)
        ->and($run->pendingUnits())->toBe(['items' => ['a']])
        ->and(RecordCompletion::recorded())->toBe([]);

    $this->work();

    expect(TestUnit::executions())->toBe(['items:a'])
        ->and($run->status())->toBe(RunStatus::Completed)
        ->and(RecordCompletion::recorded())->toBe(["{$run->id()}:complete"]);
});
