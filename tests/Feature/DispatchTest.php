<?php

declare(strict_types=1);

use Iany00\WorkRegistry\Exceptions\NotInRun;
use Iany00\WorkRegistry\Exceptions\RunNotFound;
use Iany00\WorkRegistry\Facades\WorkRegistry;
use Iany00\WorkRegistry\RunStatus;
use Iany00\WorkRegistry\Tests\Fixtures\EncryptedCompletion;
use Iany00\WorkRegistry\Tests\Fixtures\RecordCompletion;
use Iany00\WorkRegistry\Tests\Fixtures\TestUnit;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Redis;

test('with the sync driver, the seal is what keeps the run from finishing too early', function () {
    config(['queue.default' => 'sync']);

    $run = WorkRegistry::start('import')->onComplete(new RecordCompletion);

    // Each unit runs (and is released) inside dispatch(): without the seal, the
    // run would look finished right after the first one.
    $run->dispatch(new TestUnit('a', children: [new TestUnit('a-child')]));
    $run->dispatch(new TestUnit('b'));

    expect($run->status())->toBe(RunStatus::Running)
        ->and(RecordCompletion::recorded())->toBe([]);

    $run->seal();

    expect($run->status())->toBe(RunStatus::Completed)
        ->and($run->progress()['completed'])->toBe(3)
        ->and(RecordCompletion::recorded())->toBe(["{$run->id()}:complete"]);
});

test('a unit whose push failed stays pending until someone releases it', function () {
    $run = WorkRegistry::start('import')->onComplete(new RecordCompletion);

    // The database queue has no jobs table here: the push itself throws. The registry
    // cannot know whether the job reached the queue, so it never guesses "no".
    expect(fn() => $run->dispatch((new TestUnit('lost'))->onConnection('database')))->toThrow(QueryException::class);

    $run->seal();

    expect($run->status())->toBe(RunStatus::Sealed)
        ->and($run->pendingUnits())->toBe(['items' => ['lost']]);

    $this->artisan('work-registry:release', ['run' => $run->id(), 'bucket' => 'items', 'unit' => 'lost', '--failed' => true])
        ->expectsOutputToContain('completed_with_errors')
        ->assertSuccessful();

    expect($run->progress()['failed'])->toBe(1);
});

test('releasing a unit that is not pending fails loudly', function () {
    $run = WorkRegistry::start('import');

    $this->artisan('work-registry:release', ['run' => $run->id(), 'bucket' => 'items', 'unit' => 'nope'])
        ->expectsOutputToContain('is not pending')
        ->assertFailed();

    $this->artisan('work-registry:release', ['run' => 'missing', 'bucket' => 'items', 'unit' => 'nope'])
        ->assertFailed();
});

test('sealing an unknown run is an error, not a silent no-op', function () {
    WorkRegistry::run('typo')->seal();
})->throws(RunNotFound::class);

test('encrypted callbacks are stored encrypted', function () {
    $run = WorkRegistry::start('import')->onComplete(new EncryptedCompletion);

    $stored = (string) Redis::hget("work-registry:{{$run->id()}}:run", 'on_complete');

    expect($stored)->toStartWith('encrypted:')
        ->and($stored)->not->toContain('EncryptedCompletion');

    config(['queue.default' => 'sync']);
    $run->seal();

    expect(RecordCompletion::recorded())->toBe(["{$run->id()}:encrypted"])
        ->and($run->state()->callbackDispatchedAt)->not->toBeNull();
});

test('a job outside any run cannot reach a run', function () {
    (new TestUnit('a'))->run();
})->throws(NotInRun::class);

test('a duplicate unit is logged in debug mode', function () {
    config(['app.debug' => true]);
    app()->forgetInstance(Iany00\WorkRegistry\Registry::class);
    Log::shouldReceive('warning')->once()->withArgs(fn(string $message) => str_contains($message, '[items:a] is already pending'));

    $run = WorkRegistry::start('import');
    $run->dispatch(new TestUnit('a'));
    $run->dispatch(new TestUnit('a'));
});
