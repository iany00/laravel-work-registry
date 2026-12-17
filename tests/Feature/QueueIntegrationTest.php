<?php

declare(strict_types=1);

use Iany00\WorkRegistry\Events\RunCancelled;
use Iany00\WorkRegistry\Events\RunFinished;
use Iany00\WorkRegistry\Events\RunStarted;
use Iany00\WorkRegistry\Events\UnitCompleted;
use Iany00\WorkRegistry\Events\UnitFailed;
use Iany00\WorkRegistry\Exceptions\RunAlreadyFinished;
use Iany00\WorkRegistry\Exceptions\RunAlreadySealed;
use Iany00\WorkRegistry\Facades\WorkRegistry;
use Iany00\WorkRegistry\RunStatus;
use Iany00\WorkRegistry\Tests\Fixtures\RecordCompletion;
use Iany00\WorkRegistry\Tests\Fixtures\TestUnit;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Redis;

/*
 | Real Redis queue, real worker loop (queue:work in this process): the unit's
 | lifecycle is driven by the same JobProcessed / JobFailed events as in production.
 */

test('a run with discovered work completes exactly once, after the last unit', function () {
    $run = WorkRegistry::start('catalog-sync', meta: ['account' => 42])
        ->onComplete(new RecordCompletion('complete'))
        ->onCompleteWithErrors(new RecordCompletion('partial'));

    // Page 1 discovers page 2, which discovers page 3 and an image.
    $run->dispatch(new TestUnit('store-1:page-1', 'products', objects: [1, 2], children: [
        new TestUnit('store-1:page-2', 'products', objects: [3, 4], children: [
            new TestUnit('store-1:page-3', 'products', objects: [5]),
            new TestUnit('product-3', 'images'),
        ]),
    ]));
    $run->dispatch(new TestUnit('store-2:page-1', 'products', objects: [6]));
    $run->seal();

    expect($run->status())->toBe(RunStatus::Sealed);

    $this->work();

    expect($run->status())->toBe(RunStatus::Completed)
        ->and($run->progress())->toBe([
            'processed' => 6,
            'pending' => ['images' => 0, 'products' => 0],
            'completed' => 5,
            'failed' => 0,
        ])
        ->and($run->meta())->toBe(['account' => 42])
        ->and(RecordCompletion::recorded())->toBe(["{$run->id()}:complete"]);
});

test('units that finish before the orchestrator seals cannot complete the run', function () {
    $run = WorkRegistry::start('import')->onComplete(new RecordCompletion);
    $run->dispatch(new TestUnit('a'));

    $this->work(); // every unit done, but the orchestrator has not said "that's all"

    expect($run->status())->toBe(RunStatus::Running)
        ->and(RecordCompletion::recorded())->toBe([]);

    $run->seal(); // the seal drains the run: the orchestrator dispatches the callback

    $this->work();

    expect($run->status())->toBe(RunStatus::Completed)
        ->and(RecordCompletion::recorded())->toBe(["{$run->id()}:complete"]);
});

test('a retried unit stays pending until its final attempt, and counts objects once', function () {
    $run = WorkRegistry::start('import');
    $run->dispatch(new TestUnit('flaky', objects: [1, 2, 3], behaviour: 'flaky'));
    $run->seal();

    $this->work();

    expect(TestUnit::executions())->toBe(['items:flaky', 'items:flaky'])
        ->and($run->status())->toBe(RunStatus::Completed)
        ->and($run->progress()['processed'])->toBe(3)
        ->and($run->progress()['failed'])->toBe(0);
});

test('a job released back onto the queue keeps its unit pending', function () {
    $run = WorkRegistry::start('import');
    $run->dispatch(new TestUnit('rate-limited', behaviour: 'release'));
    $run->seal();

    Artisan::call('queue:work', ['connection' => 'redis', '--once' => true]);

    expect($run->status())->toBe(RunStatus::Sealed)
        ->and($run->pendingUnits())->toBe(['items' => ['rate-limited']]);

    $this->work();

    expect($run->status())->toBe(RunStatus::Completed);
});

test('a unit that fails for good is released, and the run completes with errors', function () {
    $run = WorkRegistry::start('import')
        ->onComplete(new RecordCompletion('complete'))
        ->onCompleteWithErrors(new RecordCompletion('partial'));

    $run->dispatch(new TestUnit('broken', behaviour: 'fail'));
    $run->dispatch(new TestUnit('fine'));
    $run->seal();

    $this->work();

    expect(TestUnit::executions())->toContain('items:broken')
        ->and(array_count_values(TestUnit::executions())['items:broken'])->toBe(3) // $tries = 3
        ->and($run->status())->toBe(RunStatus::CompletedWithErrors)
        ->and($run->progress()['failed'])->toBe(1)
        ->and($run->progress()['completed'])->toBe(1)
        ->and(RecordCompletion::recorded())->toBe(["{$run->id()}:partial"]);
});

test('a unit that is already pending is not dispatched twice', function () {
    $run = WorkRegistry::start('import');

    expect($run->dispatch(new TestUnit('a')))->toBeTrue()
        ->and($run->dispatch(new TestUnit('a')))->toBeFalse();

    $run->seal();
    $this->work();

    expect(TestUnit::executions())->toBe(['items:a'])
        ->and($run->state()->registered)->toBe(1);
});

test('cancelling skips queued units, rejects new ones and finishes without callbacks', function () {
    $run = WorkRegistry::start('import')->onComplete(new RecordCompletion);
    $run->dispatch(new TestUnit('a', objects: [1]));
    $run->dispatch(new TestUnit('b', objects: [2]));

    $run->cancel();

    expect($run->isCancelled())->toBeTrue()
        ->and($run->dispatch(new TestUnit('c')))->toBeFalse();

    $this->work();

    expect(TestUnit::executions())->toBe([]) // the middleware skipped both
        ->and($run->status())->toBe(RunStatus::Cancelled)
        ->and($run->isFinished())->toBeTrue()
        ->and($run->progress()['processed'])->toBe(0)
        ->and(RecordCompletion::recorded())->toBe([]);
});

test('a unit can cancel its own run', function () {
    $run = WorkRegistry::start('import');
    $run->dispatch(new TestUnit('a', behaviour: 'cancel', children: [new TestUnit('never')]));
    $run->seal();

    $this->work();

    expect(TestUnit::executions())->toBe(['items:a'])
        ->and($run->status())->toBe(RunStatus::Cancelled);
});

test('it fires lifecycle events', function () {
    $events = [];
    Event::listen([RunStarted::class, UnitCompleted::class, UnitFailed::class, RunFinished::class, RunCancelled::class], function (object $event) use (&$events) {
        $events[] = $event;
    });

    $run = WorkRegistry::start('import', ['source' => 'marketplace']);
    $run->dispatch(new TestUnit('ok'));
    $run->dispatch(new TestUnit('broken', behaviour: 'fail'));
    $run->seal();
    $this->work();

    $classes = array_map(fn(object $event) => $event::class, $events);

    expect($classes[0])->toBe(RunStarted::class)
        ->and($classes)->toContain(UnitCompleted::class, UnitFailed::class)
        ->and(end($classes))->toBe(RunFinished::class)
        ->and(array_count_values($classes)[RunFinished::class])->toBe(1);

    $failed = collect($events)->first(fn($event) => $event instanceof UnitFailed);
    $completed = end($events);

    expect($failed->unitId)->toBe('broken')
        ->and($failed->exception)->toBeInstanceOf(RuntimeException::class)
        ->and($completed->status)->toBe(RunStatus::CompletedWithErrors)
        ->and($completed->state->failed)->toBe(1);
});

test('the unit identity travels in the queue payload', function () {
    $run = WorkRegistry::start('import');
    $run->dispatch(new TestUnit('store-1:page-1', 'products'));

    $payload = json_decode((string) Redis::lindex('queues:default', 0), true);

    expect($payload['workRegistry'])->toBe(['run' => $run->id(), 'bucket' => 'products', 'unit' => 'store-1:page-1']);
});

test('callbacks must be attached before the seal', function () {
    WorkRegistry::start('import')->seal()->onComplete(new RecordCompletion);
})->throws(RunAlreadySealed::class);

test('dispatching into a finished run is a programming error', function () {
    WorkRegistry::start('import')->seal()->dispatch(new TestUnit('late'));
})->throws(RunAlreadyFinished::class);

test('find returns null for unknown runs', function () {
    expect(WorkRegistry::find('missing'))->toBeNull()
        ->and(WorkRegistry::find(WorkRegistry::start('import')->id()))->not->toBeNull();
});
