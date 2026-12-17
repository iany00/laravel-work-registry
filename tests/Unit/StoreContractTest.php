<?php

declare(strict_types=1);

use Iany00\WorkRegistry\RunStatus;
use Iany00\WorkRegistry\Store\ArrayStore;
use Iany00\WorkRegistry\Store\RedisStore;
use Iany00\WorkRegistry\Store\RegisterResult;
use Iany00\WorkRegistry\Store\Store;
use Iany00\WorkRegistry\UnitOutcome;
use Illuminate\Redis\RedisManager;

/*
 | One behavioural contract, three implementations: the Lua scripts through both
 | Redis clients, and the in-memory store behind WorkRegistry::fake().
 */

function store(string $kind): Store
{
    if ($kind === 'array') {
        return new ArrayStore;
    }

    $config = config('database.redis');
    $redis = new RedisManager(app(), $kind, is_array($config) ? $config : []);

    return new RedisStore($redis, 'default', 'work-registry:', ttl: 600, retain: 60);
}

dataset('stores', ['phpredis', 'predis', 'array']);

test('a new run is running, with nothing pending', function (string $kind) {
    $store = store($kind);
    $store->create('r1', 'import', ['account' => 7]);

    $state = $store->state('r1');

    expect($state->name)->toBe('import')
        ->and($state->meta)->toBe(['account' => 7])
        ->and($state->status)->toBe(RunStatus::Running)
        ->and($state->pending())->toBe(0)
        ->and($state->isSealed())->toBeFalse()
        ->and($state->isFinished())->toBeFalse();
})->with('stores');

test('registering is idempotent while a unit is pending', function (string $kind) {
    $store = store($kind);
    $store->create('r1', 'import', []);

    expect($store->register('r1', 'products', 'store-1:page-1'))->toBe(RegisterResult::Registered)
        ->and($store->register('r1', 'products', 'store-1:page-1'))->toBe(RegisterResult::Duplicate)
        ->and($store->register('r1', 'images', 'store-1:page-1'))->toBe(RegisterResult::Registered)
        ->and($store->state('r1')->registered)->toBe(2)
        ->and($store->state('r1')->pendingByBucket)->toBe(['images' => 1, 'products' => 1]);
})->with('stores');

test('the seal keeps the run open even when every unit is done', function (string $kind) {
    $store = store($kind);
    $store->create('r1', 'import', []);
    $store->register('r1', 'products', 'a');

    $release = $store->release('r1', 'products', 'a', UnitOutcome::Completed);

    expect($release->released)->toBeTrue()
        ->and($release->finalStatus)->toBeNull()
        ->and($store->state('r1')->status)->toBe(RunStatus::Running);

    $seal = $store->seal('r1');

    expect($seal->finalStatus)->toBe(RunStatus::Completed)
        ->and($store->state('r1')->status)->toBe(RunStatus::Completed);
})->with('stores');

test('after the seal, the last release finalizes the run', function (string $kind) {
    $store = store($kind);
    $store->create('r1', 'import', []);
    $store->register('r1', 'products', 'a');
    $store->register('r1', 'products', 'b');

    expect($store->seal('r1')->finalStatus)->toBeNull()
        ->and($store->state('r1')->status)->toBe(RunStatus::Sealed)
        ->and($store->release('r1', 'products', 'a', UnitOutcome::Completed)->finalStatus)->toBeNull()
        ->and($store->release('r1', 'products', 'b', UnitOutcome::Completed)->finalStatus)->toBe(RunStatus::Completed);

    $state = $store->state('r1');

    expect($state->completed)->toBe(2)
        ->and($state->pending())->toBe(0)
        ->and($state->isFinished())->toBeTrue();
})->with('stores');

test('a unit is released at most once', function (string $kind) {
    $store = store($kind);
    $store->create('r1', 'import', []);
    $store->register('r1', 'products', 'a');
    $store->register('r1', 'products', 'b');
    $store->seal('r1');

    expect($store->release('r1', 'products', 'a', UnitOutcome::Completed)->released)->toBeTrue()
        ->and($store->release('r1', 'products', 'a', UnitOutcome::Completed)->released)->toBeFalse()
        ->and($store->release('r1', 'products', 'a', UnitOutcome::Failed)->released)->toBeFalse()
        ->and($store->state('r1')->completed)->toBe(1)
        ->and($store->state('r1')->failed)->toBe(0)
        ->and($store->state('r1')->isFinished())->toBeFalse();
})->with('stores');

test('sealing twice is harmless', function (string $kind) {
    $store = store($kind);
    $store->create('r1', 'import', []);

    expect($store->seal('r1')->finalStatus)->toBe(RunStatus::Completed)
        ->and($store->seal('r1')->released)->toBeFalse();
})->with('stores');

test('a failed unit completes the run with errors', function (string $kind) {
    $store = store($kind);
    $store->create('r1', 'import', []);
    $store->register('r1', 'products', 'a');
    $store->register('r1', 'products', 'b');
    $store->seal('r1');
    $store->release('r1', 'products', 'a', UnitOutcome::Failed);

    expect($store->release('r1', 'products', 'b', UnitOutcome::Completed)->finalStatus)->toBe(RunStatus::CompletedWithErrors)
        ->and($store->state('r1')->failed)->toBe(1);
})->with('stores');

test('nothing can be registered into a finished or missing run', function (string $kind) {
    $store = store($kind);
    $store->create('r1', 'import', []);
    $store->seal('r1');

    expect($store->register('r1', 'products', 'late'))->toBe(RegisterResult::RunFinished)
        ->and($store->register('nope', 'products', 'a'))->toBe(RegisterResult::RunMissing)
        ->and($store->release('nope', 'products', 'a', UnitOutcome::Completed)->released)->toBeFalse();
})->with('stores');

test('cancelling releases the seal and finishes once in-flight units drain', function (string $kind) {
    $store = store($kind);
    $store->create('r1', 'import', []);
    $store->register('r1', 'products', 'a');

    $cancel = $store->cancel('r1');

    expect($cancel->cancelledNow)->toBeTrue()
        ->and($cancel->finalStatus)->toBeNull()
        ->and($store->state('r1')->status)->toBe(RunStatus::Cancelled)
        ->and($store->register('r1', 'products', 'b'))->toBe(RegisterResult::RunCancelled)
        ->and($store->cancel('r1')->cancelledNow)->toBeFalse()
        ->and($store->seal('r1')->released)->toBeFalse()
        ->and($store->release('r1', 'products', 'a', UnitOutcome::Completed)->finalStatus)->toBe(RunStatus::Cancelled);
})->with('stores');

test('cancelling an idle run finishes it immediately', function (string $kind) {
    $store = store($kind);
    $store->create('r1', 'import', []);

    expect($store->cancel('r1')->finalStatus)->toBe(RunStatus::Cancelled)
        ->and($store->cancel('r1')->cancelledNow)->toBeFalse()
        ->and($store->cancel('nope')->runMissing)->toBeTrue();
})->with('stores');

test('an object is counted once per run', function (string $kind) {
    $store = store($kind);
    $store->create('r1', 'import', []);

    expect($store->markProcessed('r1', 'products', '42'))->toBeTrue()
        ->and($store->markProcessed('r1', 'products', '42'))->toBeFalse()
        ->and($store->markProcessed('r1', 'images', '42'))->toBeTrue()
        ->and($store->markProcessed('nope', 'products', '42'))->toBeNull();

    expect($store->state('r1')->processed)->toBe(2)
        ->and($store->state('r1')->processedByBucket)->toBe(['images' => 1, 'products' => 1]);

    $store->seal('r1');

    expect($store->markProcessed('r1', 'products', '43'))->toBeFalse();
})->with('stores');

test('callbacks can only be attached before the seal', function (string $kind) {
    $store = store($kind);
    $store->create('r1', 'import', []);

    expect($store->attachCallback('r1', RunStatus::Completed, 'payload'))->toBeTrue()
        ->and($store->state('r1')->hasCallbackFor(RunStatus::Completed))->toBeTrue()
        ->and($store->state('r1')->hasCallbackFor(RunStatus::CompletedWithErrors))->toBeFalse();

    $store->register('r1', 'products', 'a');
    $store->seal('r1');

    expect($store->attachCallback('r1', RunStatus::Completed, 'other'))->toBeFalse()
        ->and($store->attachCallback('nope', RunStatus::Completed, 'payload'))->toBeNull();
})->with('stores');

test('it lists the exact pending units per bucket', function (string $kind) {
    $store = store($kind);
    $store->create('r1', 'import', []);
    $store->register('r1', 'products', 'store-2:page-1');
    $store->register('r1', 'products', 'store-1:page-3');
    $store->register('r1', 'images', 'product-9');
    $store->release('r1', 'images', 'product-9', UnitOutcome::Completed);

    expect($store->pendingUnits('r1'))->toBe(['products' => ['store-1:page-3', 'store-2:page-1']])
        ->and($store->state('r1')->pendingByBucket)->toBe(['images' => 0, 'products' => 2]);
})->with('stores');

test('purging removes the run', function (string $kind) {
    $store = store($kind);
    $store->create('r1', 'import', []);
    $store->register('r1', 'products', 'a');
    $store->markProcessed('r1', 'products', '1');
    $store->purge('r1');

    expect($store->state('r1'))->toBeNull()
        ->and($store->pendingUnits('r1'))->toBe([]);
})->with('stores');

test('bucket names are validated', function (string $kind) {
    $store = store($kind);
    $store->create('r1', 'import', []);

    $store->register('r1', 'products:evil', 'a');
})->with('stores')->throws(InvalidArgumentException::class);

test('a finishing release carries the run snapshot', function (string $kind) {
    $store = store($kind);
    $store->create('r1', 'import', ['source' => 'x']);
    $store->attachCallback('r1', RunStatus::Completed, 'payload');
    $store->attachCallback('r1', RunStatus::CompletedWithErrors, 'other payload');
    $store->register('r1', 'products', 'a');
    $store->register('r1', 'products', 'b');
    $store->markProcessed('r1', 'products', '1');
    $store->seal('r1');

    expect($store->release('r1', 'products', 'a', UnitOutcome::Completed)->finalState)->toBeNull();

    $release = $store->release('r1', 'products', 'b', UnitOutcome::Completed);
    $state = $release->finalState;

    expect($release->callback)->toBe('payload') // the one owed for `completed`
        ->and($state->status)->toBe(RunStatus::Completed)
        ->and($state->meta)->toBe(['source' => 'x'])
        ->and($state->completed)->toBe(2)
        ->and($state->processed)->toBe(1)
        ->and($state->callbackMissing())->toBeTrue();

    $store->markCallbackDispatched('r1');

    expect($store->state('r1')->callbackMissing())->toBeFalse();
})->with('stores');

test('a cancellation that finishes the run carries the snapshot too', function (string $kind) {
    $store = store($kind);
    $store->create('r1', 'import', []);

    $cancellation = $store->cancel('r1');

    expect($cancellation->finalState->status)->toBe(RunStatus::Cancelled)
        ->and($store->isCancelled('r1'))->toBeTrue()
        ->and($store->isCancelled('nope'))->toBeNull();
})->with('stores');

test('releasing into an expired run does not resurrect it', function (string $kind) {
    $store = store($kind);
    $store->create('r1', 'import', []);
    $store->register('r1', 'products', 'a');
    $store->purge('r1');

    expect($store->release('r1', 'products', 'a', UnitOutcome::Completed)->released)->toBeFalse()
        ->and($store->state('r1'))->toBeNull();
})->with('stores');
