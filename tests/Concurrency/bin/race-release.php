<?php

declare(strict_types=1);

/*
 | One contender in the release race. Usage: race-release.php <lua|naive> <runId> <unitId>
 | Waits at a barrier, releases its unit, prints "finalized" if it believes it
 | finished the run, "released" otherwise.
 */

use Iany00\WorkRegistry\Store\RedisStore;
use Iany00\WorkRegistry\UnitOutcome;
use Illuminate\Container\Container;
use Illuminate\Redis\RedisManager;

require dirname(__DIR__, 3).'/vendor/autoload.php';

[, $mode, $runId, $unitId] = $argv;

$client = getenv('REDIS_CLIENT') ?: 'phpredis';
$redis = new RedisManager(new Container, $client, [
    'options' => ['prefix' => getenv('REDIS_PREFIX') ?: ''],
    'default' => ['host' => getenv('REDIS_HOST') ?: '127.0.0.1', 'port' => (int) (getenv('REDIS_PORT') ?: 6379)],
]);
$connection = $redis->connection();
$store = new RedisStore($redis, 'default', 'work-registry:', 600, 60);
[, $units] = $store->keys($runId);

$connection->incr("race:{$runId}:ready");

while (! $connection->exists("race:{$runId}:go")) {
    usleep(200);
}

if ($mode === 'lua') {
    echo $store->release($runId, 'items', $unitId, UnitOutcome::Completed)->finalStatus !== null ? 'finalized' : 'released';

    exit(0);
}

// The naive version: remove, then (separately) check if anything is left.
$connection->srem($units, "items:{$unitId}");
usleep(1000); // any real work, GC pause or network hop between the two steps
echo (int) $connection->scard($units) === 1 ? 'finalized' : 'released'; // 1 = only the seal is left
