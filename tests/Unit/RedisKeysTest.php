<?php

declare(strict_types=1);

use Iany00\WorkRegistry\Store\RedisStore;
use Iany00\WorkRegistry\Tests\TestCase;
use Iany00\WorkRegistry\UnitOutcome;
use Illuminate\Support\Facades\Redis;

function redisStore(int $ttl = 600, int $retain = 60): RedisStore
{
    return new RedisStore(app('redis'), 'default', 'work-registry:', $ttl, $retain);
}

/** @return list<string> keys in Redis (with the connection prefix) for a run */
function runKeys(string $runId): array
{
    /** @var list<string> $keys */
    $keys = Redis::connection()->eval("return redis.call('KEYS', ARGV[1])", 0, TestCase::prefix()."work-registry:{{$runId}}:*");
    sort($keys);

    return $keys;
}

function ttlOf(string $fullKey): int
{
    return (int) Redis::connection()->eval("return redis.call('TTL', ARGV[1])", 0, $fullKey);
}

test('every key of a run shares the {runId} hash tag, so it fits in one Cluster slot', function () {
    $store = redisStore();
    $store->create('01jfabc', 'import', []);
    $store->register('01jfabc', 'products', 'a');
    $store->markProcessed('01jfabc', 'products', '1');

    $prefix = TestCase::prefix();

    expect(runKeys('01jfabc'))->toBe([
        "{$prefix}work-registry:{01jfabc}:processed",
        "{$prefix}work-registry:{01jfabc}:run",
        "{$prefix}work-registry:{01jfabc}:units",
    ]);
});

test('every write refreshes the TTL of every key', function () {
    $store = redisStore(ttl: 500);
    $store->create('r1', 'import', []);
    $store->register('r1', 'products', 'a');
    $store->markProcessed('r1', 'products', '1');

    foreach (runKeys('r1') as $key) {
        expect(ttlOf($key))->toBeGreaterThan(490)->toBeLessThanOrEqual(500);
    }
});

test('a finished run is only retained for a short time', function () {
    $store = redisStore(ttl: 500, retain: 30);
    $store->create('r1', 'import', []);
    $store->register('r1', 'products', 'a');
    $store->markProcessed('r1', 'products', '1');
    $store->seal('r1');
    $store->release('r1', 'products', 'a', UnitOutcome::Completed);

    foreach (runKeys('r1') as $key) {
        expect(ttlOf($key))->toBeGreaterThan(0)->toBeLessThanOrEqual(30);
    }
});

test('no key is left behind after purge', function () {
    $store = redisStore();
    $store->create('r1', 'import', []);
    $store->register('r1', 'products', 'a');
    $store->markProcessed('r1', 'products', '1');
    $store->purge('r1');

    expect(runKeys('r1'))->toBe([]);
});
