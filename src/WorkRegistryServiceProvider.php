<?php

declare(strict_types=1);

namespace Iany00\WorkRegistry;

use Iany00\WorkRegistry\Console\InspectCommand;
use Iany00\WorkRegistry\Console\ReleaseCommand;
use Iany00\WorkRegistry\Queue\PayloadTag;
use Iany00\WorkRegistry\Queue\ReleaseUnits;
use Iany00\WorkRegistry\Store\RedisStore;
use Illuminate\Contracts\Config\Repository as Config;
use Illuminate\Contracts\Events\Dispatcher as Events;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Queue\Queue;
use Illuminate\Support\ServiceProvider;

final class WorkRegistryServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/work-registry.php', 'work-registry');

        $this->app->singleton(Registry::class, static function (Application $app): Registry {
            $config = $app->make(Config::class);

            $store = new RedisStore(
                $app->make('redis'),
                self::stringOrNull($config->get('work-registry.connection')),
                self::stringOrNull($config->get('work-registry.prefix')) ?? 'work-registry:',
                self::int($config->get('work-registry.ttl'), 86400),
                self::int($config->get('work-registry.retain_finished_for'), 3600),
            );

            return new Registry($store, $app, (bool) $config->get('app.debug', false));
        });
    }

    public function boot(): void
    {
        // Laravel appends one hook per call. Our hook always writes the same payload key,
        // so a second boot (tests) only adds a redundant hook, never a different tag.
        Queue::createPayloadUsing(static fn($connection, $queue, array $payload): array => PayloadTag::for($payload));

        $events = $this->app->make(Events::class);
        $events->listen(JobProcessed::class, [ReleaseUnits::class, 'processed']);
        $events->listen(JobFailed::class, [ReleaseUnits::class, 'failed']);

        if ($this->app->runningInConsole()) {
            $this->commands([InspectCommand::class, ReleaseCommand::class]);

            $this->publishes([
                __DIR__.'/../config/work-registry.php' => $this->app->configPath('work-registry.php'),
            ], 'work-registry-config');
        }
    }

    private static function stringOrNull(mixed $value): ?string
    {
        return is_string($value) && $value !== '' ? $value : null;
    }

    private static function int(mixed $value, int $default): int
    {
        return is_numeric($value) && (int) $value > 0 ? (int) $value : $default;
    }
}
