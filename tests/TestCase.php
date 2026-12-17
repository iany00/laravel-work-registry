<?php

declare(strict_types=1);

namespace Iany00\WorkRegistry\Tests;

use Iany00\WorkRegistry\WorkRegistryServiceProvider;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Redis;
use Orchestra\Testbench\TestCase as Orchestra;

abstract class TestCase extends Orchestra
{
    protected function setUp(): void
    {
        parent::setUp();

        self::flushTestKeys();
    }

    protected function getPackageProviders($app): array
    {
        return [WorkRegistryServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        // A fixed key, so ShouldBeEncrypted callbacks work on a fresh install (CI, Docker),
        // not only where testbench's skeleton happens to have an .env file.
        $app['config']->set('app.key', 'base64:'.base64_encode(str_repeat('k', 32)));
    }

    /**
     * Delete only this suite's keys (queue and registry), never the whole database.
     */
    public static function flushTestKeys(): void
    {
        if (self::prefix() === '') {
            throw new \RuntimeException('Set REDIS_PREFIX: without it the suite would delete every key of the database.');
        }

        Redis::connection()->eval(
            "for _, key in ipairs(redis.call('KEYS', ARGV[1])) do redis.call('DEL', key) end return 1",
            0,
            self::prefix().'*',
        );
    }

    public static function prefix(): string
    {
        $prefix = getenv('REDIS_PREFIX');

        return is_string($prefix) ? $prefix : '';
    }

    /**
     * Process the queue in this process, like a worker would, until it is empty.
     */
    protected function work(): void
    {
        Artisan::call('queue:work', [
            'connection' => 'redis',
            '--stop-when-empty' => true,
            '--sleep' => 0,
            '--backoff' => 0,
        ]);
    }
}
