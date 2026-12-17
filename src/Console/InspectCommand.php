<?php

declare(strict_types=1);

namespace Iany00\WorkRegistry\Console;

use Iany00\WorkRegistry\Registry;
use Illuminate\Console\Command;
use Symfony\Component\Console\Attribute\AsCommand;

#[AsCommand(name: 'work-registry:inspect')]
final class InspectCommand extends Command
{
    protected $signature = 'work-registry:inspect
        {run : The run id}
        {--limit=20 : How many pending unit ids to list per bucket}';

    protected $description = 'Show the status, progress and pending units of a work registry run';

    public function handle(Registry $registry): int
    {
        $runId = (string) $this->argument('run');
        $run = $registry->find($runId);

        if ($run === null) {
            $this->components->error("Run [{$runId}] does not exist or has expired.");

            return self::FAILURE;
        }

        $state = $run->state();
        $limit = max(1, (int) $this->option('limit'));

        $this->newLine();
        $this->components->twoColumnDetail("<fg=gray>Run</> <options=bold>{$state->name}</>", $state->id);
        $this->components->twoColumnDetail('Status', $state->status->value);
        $this->components->twoColumnDetail('Started', $state->createdAt->toDateTimeString().' ('.$state->createdAt->diffForHumans().')');
        $this->components->twoColumnDetail('Sealed', $state->sealedAt?->toDateTimeString() ?? '<fg=yellow>not yet</>: the run cannot finish before seal()');
        $this->components->twoColumnDetail('Finished', $state->finishedAt?->toDateTimeString() ?? '-');

        if ($state->callbackMissing()) {
            $this->components->twoColumnDetail('Callback', '<fg=red>never dispatched</>: the finishing process failed before queueing it');
        } elseif ($state->callbackDispatchedAt !== null) {
            $this->components->twoColumnDetail('Callback', 'dispatched '.$state->callbackDispatchedAt->toDateTimeString());
        }
        $this->components->twoColumnDetail('Units', "{$state->registered} registered · {$state->completed} completed · {$state->failed} failed · {$state->pending()} pending");
        $this->components->twoColumnDetail('Processed objects', (string) $state->processed);

        $pending = $run->pendingUnits();

        if ($pending === []) {
            $this->newLine();
            $this->components->info('No pending units.');

            return self::SUCCESS;
        }

        $rows = [];

        foreach ($pending as $bucket => $unitIds) {
            $shown = array_slice($unitIds, 0, $limit);
            $more = count($unitIds) - count($shown);

            $rows[] = [$bucket, count($unitIds), implode("\n", $shown).($more > 0 ? "\n… {$more} more" : '')];
        }

        $this->newLine();
        $this->table(['Bucket', 'Pending', 'Units'], $rows);

        return self::SUCCESS;
    }
}
