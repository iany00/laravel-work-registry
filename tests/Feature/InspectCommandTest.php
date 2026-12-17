<?php

declare(strict_types=1);

use Iany00\WorkRegistry\Facades\WorkRegistry;
use Iany00\WorkRegistry\Tests\Fixtures\TestUnit;

test('it shows status, counters and the exact pending units', function () {
    $run = WorkRegistry::start('catalog-sync');
    $run->dispatch(new TestUnit('store-501:page-2', 'products'));
    $run->dispatch(new TestUnit('store-502:page-1', 'products'));
    $run->dispatch(new TestUnit('product-9', 'images'));
    $run->markProcessed('products', 'c-1');

    $this->artisan('work-registry:inspect', ['run' => $run->id(), '--limit' => 1])
        ->expectsOutputToContain('catalog-sync')
        ->expectsOutputToContain('running')
        ->expectsOutputToContain('not yet')
        ->expectsOutputToContain('3 registered · 0 completed · 0 failed · 3 pending')
        ->expectsOutputToContain('store-501:page-2')
        ->expectsOutputToContain('… 1 more')
        ->expectsOutputToContain('product-9')
        ->assertSuccessful();
});

test('it reports a finished run', function () {
    $run = WorkRegistry::start('catalog-sync')->seal();

    $this->artisan('work-registry:inspect', ['run' => $run->id()])
        ->expectsOutputToContain('completed')
        ->expectsOutputToContain('No pending units.')
        ->assertSuccessful();
});

test('it fails for an unknown run', function () {
    $this->artisan('work-registry:inspect', ['run' => 'nope'])
        ->expectsOutputToContain('does not exist')
        ->assertFailed();
});
