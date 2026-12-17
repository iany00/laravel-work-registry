<?php

declare(strict_types=1);

namespace Iany00\WorkRegistry\Queue;

use Iany00\WorkRegistry\Contracts\TrackedUnit;

/**
 * Adds the unit identity to the queue payload when a tracked job is pushed, so
 * the listener can release it without unserializing the job.
 *
 * @internal
 */
final class PayloadTag
{
    public const string KEY = 'workRegistry';

    /**
     * @param array<array-key, mixed> $payload
     *
     * @return array<string, array{run: string, bucket: string, unit: string}>
     */
    public static function for(array $payload): array
    {
        $job = is_array($payload['data'] ?? null) ? ($payload['data']['command'] ?? null) : null;

        if (! $job instanceof TrackedUnit || $job->runId() === null) {
            return [];
        }

        return [self::KEY => ['run' => $job->runId(), 'bucket' => $job->bucket(), 'unit' => $job->unitId()]];
    }

    /**
     * @param array<array-key, mixed> $payload
     *
     * @return array{run: string, bucket: string, unit: string}|null
     */
    public static function read(array $payload): ?array
    {
        $tag = $payload[self::KEY] ?? null;

        if (! is_array($tag) || ! is_string($tag['run'] ?? null) || ! is_string($tag['bucket'] ?? null) || ! is_string($tag['unit'] ?? null)) {
            return null;
        }

        return ['run' => $tag['run'], 'bucket' => $tag['bucket'], 'unit' => $tag['unit']];
    }
}
