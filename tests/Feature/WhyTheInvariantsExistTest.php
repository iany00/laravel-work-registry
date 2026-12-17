<?php

declare(strict_types=1);

use Iany00\WorkRegistry\RunStatus;
use Iany00\WorkRegistry\Store\RedisStore;
use Iany00\WorkRegistry\UnitOutcome;
use Illuminate\Support\Facades\Redis;

/*
 | Regression tests for the classic bugs. Each one replays, step by step, the
 | interleaving that breaks a naive "set of pending jobs" registry, then replays
 | the same steps against the real store.
 */

/**
 * The naive registry: a plain Redis set, released and checked in separate steps.
 */
final class NaiveRegistry
{
    public int $notifications = 0;

    public function register(string $unit): void
    {
        Redis::sadd('naive:pending', $unit);
    }

    public function remove(string $unit): void
    {
        Redis::srem('naive:pending', $unit);
    }

    public function notifyIfEmpty(): void
    {
        if ((int) Redis::scard('naive:pending') === 0) {
            $this->notifications++;
        }
    }

    public function release(string $unit): void
    {
        $this->remove($unit);
        $this->notifyIfEmpty();
    }
}

function realStore(): RedisStore
{
    return new RedisStore(app('redis'), 'default', 'work-registry:', 600, 60);
}

test('naive: a unit released before it registers its child finishes the run too early, then again', function () {
    $naive = new NaiveRegistry;
    $naive->register('page-1');

    // page-1 discovers page-2, but releases itself first (e.g. try/finally).
    $naive->release('page-1');           // the set is empty for an instant...
    expect($naive->notifications)->toBe(1); // ..."import finished" while page-2 is not even queued

    $naive->register('page-2');
    $naive->release('page-2');

    expect($naive->notifications)->toBe(2); // and it finishes a second time
});

test('fixed: children are registered while the parent still holds the run open', function () {
    $store = realStore();
    $store->create('r1', 'import', []);
    $store->register('r1', 'products', 'page-1');
    $store->seal('r1');

    // Run::dispatch() registers page-2 inside page-1's handle(); page-1 is only
    // released by JobProcessed, after handle() returned.
    $store->register('r1', 'products', 'page-2');

    expect($store->release('r1', 'products', 'page-1', UnitOutcome::Completed)->finalStatus)->toBeNull()
        ->and($store->release('r1', 'products', 'page-2', UnitOutcome::Completed)->finalStatus)->toBe(RunStatus::Completed);
});

test('naive: the orchestrator is overtaken by its first unit', function () {
    $naive = new NaiveRegistry;

    $naive->register('store-1');
    $naive->release('store-1'); // a fast worker finishes store-1 before store-2 is even registered
    $naive->register('store-2');
    $naive->release('store-2');

    expect($naive->notifications)->toBe(2);
});

test('fixed: nothing finishes before the orchestrator seals', function () {
    $store = realStore();
    $store->create('r1', 'import', []);

    $store->register('r1', 'products', 'store-1');
    $first = $store->release('r1', 'products', 'store-1', UnitOutcome::Completed);
    $store->register('r1', 'products', 'store-2');
    $second = $store->release('r1', 'products', 'store-2', UnitOutcome::Completed);

    expect($first->finalStatus)->toBeNull()
        ->and($second->finalStatus)->toBeNull()
        ->and($store->seal('r1')->finalStatus)->toBe(RunStatus::Completed);
});

test('naive: two workers finishing together both see "empty" and both notify', function () {
    $naive = new NaiveRegistry;
    $naive->register('a');
    $naive->register('b');

    $naive->remove('a');      // worker A
    $naive->remove('b');      // worker B
    $naive->notifyIfEmpty();  // worker A: empty!
    $naive->notifyIfEmpty();  // worker B: empty!

    expect($naive->notifications)->toBe(2);
});

test('fixed: remove + check + finalize is one atomic script, whatever the order', function (array $order) {
    $store = realStore();
    $store->create('r1', 'import', []);
    $store->register('r1', 'products', 'a');
    $store->register('r1', 'products', 'b');
    $store->seal('r1');

    $finalized = array_filter(array_map(
        fn(string $unit) => $store->release('r1', 'products', $unit, UnitOutcome::Completed)->finalStatus,
        $order,
    ));

    expect($finalized)->toHaveCount(1);
})->with([[['a', 'b']], [['b', 'a']]]);

test('naive: a duplicate delivery decrements the counter twice', function () {
    // Counter-based variant: pending = number of jobs.
    Redis::set('naive:counter', 2);

    Redis::decr('naive:counter'); // unit a
    Redis::decr('naive:counter'); // unit a again (redelivered after a worker crash)

    expect((int) Redis::get('naive:counter'))->toBe(0); // "finished", but b is still running
});

test('fixed: units have identities, so a duplicate release is a no-op', function () {
    $store = realStore();
    $store->create('r1', 'import', []);
    $store->register('r1', 'products', 'a');
    $store->register('r1', 'products', 'b');
    $store->seal('r1');

    $store->release('r1', 'products', 'a', UnitOutcome::Completed);
    $duplicate = $store->release('r1', 'products', 'a', UnitOutcome::Completed);

    expect($duplicate->released)->toBeFalse()
        ->and($store->state('r1')->isFinished())->toBeFalse()
        ->and($store->pendingUnits('r1'))->toBe(['products' => ['b']]);
});
