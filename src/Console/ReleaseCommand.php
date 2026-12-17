<?php

declare(strict_types=1);

namespace Iany00\WorkRegistry\Console;

use Iany00\WorkRegistry\Registry;
use Iany00\WorkRegistry\UnitOutcome;
use Illuminate\Console\Command;
use Symfony\Component\Console\Attribute\AsCommand;

/**
 * Escape hatch for a unit whose job will never report back: deleted from the
 * queue by hand, lost in a failed push, or a worker that died with it for good.
 */
#[AsCommand(name: 'work-registry:release')]
final class ReleaseCommand extends Command
{
    protected $signature = 'work-registry:release
        {run : The run id}
        {bucket : The bucket of the unit}
        {unit : The unit id, as listed by work-registry:inspect}
        {--failed : Count the unit as failed instead of completed}';

    protected $description = 'Release a pending unit by hand (the run finishes if it was the last one)';

    public function handle(Registry $registry): int
    {
        $runId = (string) $this->argument('run');
        $bucket = (string) $this->argument('bucket');
        $unit = (string) $this->argument('unit');

        if ($registry->find($runId) === null) {
            $this->components->error("Run [{$runId}] does not exist or has expired.");

            return self::FAILURE;
        }

        if (! $registry->releaseUnit($runId, $bucket, $unit, $this->option('failed') ? UnitOutcome::Failed : UnitOutcome::Completed)) {
            $this->components->error("Unit [{$bucket}:{$unit}] is not pending in run [{$runId}].");

            return self::FAILURE;
        }

        $state = $registry->state($runId);
        $this->components->info("Released [{$bucket}:{$unit}]. Run status: ".($state?->status->value ?? 'expired').'.');

        return self::SUCCESS;
    }
}
