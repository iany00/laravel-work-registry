<?php

declare(strict_types=1);

namespace Iany00\WorkRegistry\Facades;

use Iany00\WorkRegistry\Registry;
use Iany00\WorkRegistry\Testing\WorkRegistryFake;
use Illuminate\Container\Container;
use Illuminate\Support\Facades\Facade;

/**
 * @method static \Iany00\WorkRegistry\Run start(string $name, array<string, mixed> $meta = [])
 * @method static \Iany00\WorkRegistry\Run|null find(string $runId)
 * @method static \Iany00\WorkRegistry\Run findOrFail(string $runId)
 * @method static \Iany00\WorkRegistry\Run run(string $runId)
 * @method static \Iany00\WorkRegistry\RunState|null state(string $runId)
 *
 * @see Registry
 * @see WorkRegistryFake
 */
final class WorkRegistry extends Facade
{
    /**
     * Swap the registry for an in-memory fake: units are recorded instead of
     * queued, and can be run with drain().
     */
    public static function fake(): WorkRegistryFake
    {
        $fake = new WorkRegistryFake(static::getFacadeApplication() ?? Container::getInstance());

        static::swap($fake);

        return $fake;
    }

    protected static function getFacadeAccessor(): string
    {
        return Registry::class;
    }
}
