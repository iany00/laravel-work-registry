<?php

declare(strict_types=1);

namespace Iany00\WorkRegistry;

use InvalidArgumentException;

/**
 * @internal
 */
final class Unit
{
    /** Bucket names are restricted so `<bucket>:<id>` can always be split back unambiguously. */
    private const string BUCKET_PATTERN = '/^[A-Za-z0-9_.\-]+$/';

    public static function member(string $bucket, string $id): string
    {
        self::assertValid($bucket, $id);

        return $bucket.':'.$id;
    }

    /**
     * @return array{0: string, 1: string}
     */
    public static function split(string $member): array
    {
        $parts = explode(':', $member, 2);

        return [$parts[0], $parts[1] ?? ''];
    }

    public static function assertValid(string $bucket, string $id): void
    {
        if (preg_match(self::BUCKET_PATTERN, $bucket) !== 1) {
            throw new InvalidArgumentException("Invalid bucket [{$bucket}]: use letters, digits, '_', '.' or '-'.");
        }

        if ($id === '') {
            throw new InvalidArgumentException("Empty id in bucket [{$bucket}].");
        }
    }
}
