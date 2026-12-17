<?php

declare(strict_types=1);

namespace Iany00\WorkRegistry;

use Iany00\WorkRegistry\Exceptions\CallbackNotRestorable;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Encryption\Encrypter;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;

/**
 * Turns completion callbacks into strings for Redis and back. Callbacks that
 * implement ShouldBeEncrypted are stored encrypted, like Laravel's queue does.
 *
 * @internal
 */
final class CallbackCodec
{
    private const string ENCRYPTED = 'encrypted:';

    public function __construct(
        private readonly Container $container,
    ) {}

    public function encode(ShouldQueue $job): string
    {
        $serialized = serialize($job);

        if ($job instanceof ShouldBeEncrypted && $this->container->bound(Encrypter::class)) {
            return self::ENCRYPTED.$this->container->make(Encrypter::class)->encrypt($serialized, false);
        }

        return $serialized;
    }

    public function decode(string $payload): object
    {
        if (str_starts_with($payload, self::ENCRYPTED)) {
            $decrypted = $this->container->make(Encrypter::class)->decrypt(substr($payload, strlen(self::ENCRYPTED)), false);
            $payload = is_string($decrypted) ? $decrypted : '';
        }

        // Same trust model as Laravel's queue payloads: written by this package to your own Redis.
        $callback = unserialize($payload);

        if (! is_object($callback)) {
            throw CallbackNotRestorable::make();
        }

        return $callback;
    }
}
