<?php

declare(strict_types=1);

use Iany00\WorkRegistry\Facades\WorkRegistry;
use Iany00\WorkRegistry\Tests\Fixtures\RecordCompletion;
use Iany00\WorkRegistry\Tests\Fixtures\TestUnit;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\ExpectationFailedException;

beforeEach(fn() => Queue::fake());

test('the fake records units instead of queueing them', function () {
    $fake = WorkRegistry::fake();

    $run = WorkRegistry::start('catalog-sync');
    $run->dispatch(new TestUnit('store-1:page-1', 'products'));
    $run->seal();

    Queue::assertNothingPushed();
    $fake->assertStarted('catalog-sync');
    $fake->assertDispatchedUnit('products', 'store-1:page-1');
    $fake->assertNotDispatchedUnit('products', 'store-1:page-2');
    $fake->assertDispatchedUnitCount(1);
    $fake->assertSealed();
});

test('drain() runs discovered units in process, with the real completion rules', function () {
    $fake = WorkRegistry::fake();

    $run = WorkRegistry::start('catalog-sync')->onComplete(new RecordCompletion);
    $run->dispatch(new TestUnit('store-1:page-1', 'products', objects: [1, 2], children: [
        new TestUnit('store-1:page-2', 'products', objects: [2, 3]),
    ]));
    $run->seal();

    $fake->drain();

    $fake->assertDispatchedUnit('products', 'store-1:page-2', fn(TestUnit $unit) => $unit->objects === [2, 3]);
    $fake->assertDispatchedUnitCount(2, 'products');
    $fake->assertProcessedCount(3);
    $fake->assertProcessedCount(3, 'products');
    $fake->assertCompleted('catalog-sync');
    $fake->assertCallbackDispatched(RecordCompletion::class);

    expect($run->progress()['completed'])->toBe(2);
});

test('drain() releases failing units as failed', function () {
    $fake = WorkRegistry::fake();

    $run = WorkRegistry::start('import')->onComplete(new RecordCompletion)->onCompleteWithErrors(new RecordCompletion('partial'));
    $run->dispatch(new TestUnit('broken', behaviour: 'fail'));
    $run->seal();
    $fake->drain();

    $fake->assertCompletedWithErrors();
    $fake->assertCallbackDispatched(RecordCompletion::class);
    expect($run->progress()['failed'])->toBe(1);
});

test('the fake cancels like the real registry', function () {
    $fake = WorkRegistry::fake();

    $run = WorkRegistry::start('import')->onComplete(new RecordCompletion);
    $run->dispatch(new TestUnit('a'));
    $run->cancel();
    $fake->drain();

    $fake->assertCancelled();
    $fake->assertNoCallbackDispatched();
});

test('assertions fail with a useful message', function () {
    $fake = WorkRegistry::fake();
    WorkRegistry::start('import');

    $fake->assertDispatchedUnit('products', 'missing');
})->throws(ExpectationFailedException::class, 'Unit [products:missing] was not dispatched.');
