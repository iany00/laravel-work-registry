<?php

declare(strict_types=1);

namespace Iany00\WorkRegistry\Tests\Fixtures;

/**
 * A deterministic "discovered work" tree for the concurrency test. Every property
 * of a node (fan-out, failures, delay, objects) derives from a hash of its id and
 * a seed, so the test process and every worker agree on it without sharing state,
 * and the expected totals are computable upfront.
 */
final class Graph
{
    public const int ROOTS = 20;

    public const int MAX_DEPTH = 3;

    public static function seed(): string
    {
        $seed = getenv('WORK_REGISTRY_SEED');

        return is_string($seed) && $seed !== '' ? $seed : '2026';
    }

    /**
     * @return list<string>
     */
    public static function roots(): array
    {
        return array_map(static fn(int $i): string => "n{$i}", range(1, self::ROOTS));
    }

    /**
     * @return list<string>
     */
    public static function children(string $node): array
    {
        if (self::depth($node) >= self::MAX_DEPTH) {
            return [];
        }

        $count = self::hash($node, 'fan-out') % 6; // 0..5, ~2.5 on average

        return array_map(static fn(int $k): string => "{$node}.{$k}", $count > 0 ? range(1, $count) : []);
    }

    public static function depth(string $node): int
    {
        return substr_count($node, '.');
    }

    /** ~5% of non-root units throw on every attempt, before discovering anything. */
    public static function doomed(string $node): bool
    {
        return self::depth($node) > 0 && self::hash($node, 'doomed') % 20 === 0;
    }

    /** ~10% of leaves throw on their first attempt, after marking their objects. */
    public static function flaky(string $node): bool
    {
        return self::children($node) === [] && self::hash($node, 'flaky') % 10 === 0;
    }

    /**
     * Objects overlap between units on purpose: markProcessed must count each once.
     *
     * @return list<string>
     */
    public static function objects(string $node): array
    {
        $count = self::hash($node, 'objects') % 6;

        return array_map(static fn(int $j): string => 'o'.(self::hash($node, "object-{$j}") % 1500), $count > 0 ? range(1, $count) : []);
    }

    public static function delayMicroseconds(string $node): int
    {
        return (self::hash($node, 'delay') % 12) * 1000;
    }

    /**
     * @return array{units: int, completed: int, failed: int, processed: int}
     */
    public static function expected(): array
    {
        $units = $completed = $failed = 0;
        $objects = [];
        $queue = self::roots();

        while (($node = array_shift($queue)) !== null) {
            $units++;

            if (self::doomed($node)) {
                $failed++;

                continue;
            }

            $completed++;
            array_push($queue, ...self::children($node));

            foreach (self::objects($node) as $object) {
                $objects[$object] = true;
            }
        }

        return ['units' => $units, 'completed' => $completed, 'failed' => $failed, 'processed' => count($objects)];
    }

    private static function hash(string $node, string $salt): int
    {
        return crc32(self::seed().'|'.$node.'|'.$salt);
    }
}
