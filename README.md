# laravel-work-registry

[![Tests](https://github.com/iany00/laravel-work-registry/actions/workflows/tests.yml/badge.svg)](https://github.com/iany00/laravel-work-registry/actions/workflows/tests.yml)
[![PHPStan](https://img.shields.io/badge/PHPStan-level%20max-brightgreen.svg)](phpstan.neon.dist)
[![Latest Version](https://img.shields.io/packagist/v/iany00/laravel-work-registry.svg)](https://packagist.org/packages/iany00/laravel-work-registry)
[![PHP Version](https://img.shields.io/packagist/dependency-v/iany00/laravel-work-registry/php.svg)](composer.json)

**A big job split into hundreds of queued jobs, where each job can discover more work. When is *all* of it done, and who announces it, exactly once?**

`laravel-work-registry` keeps a Redis registry of *units of work with an identity* (`store-501:page-2`). Atomic Lua scripts guarantee that the run finishes **exactly once**, **never early**, and **never hangs forever**. It works across any number of workers.

```php
$run = WorkRegistry::start('catalog-sync')->onComplete(new NotifySyncFinished);

foreach ($stores as $store) {
    $run->dispatch(new ImportStorePage($store, page: 1)); // page 1 will discover page 2, 3...
}

$run->seal(); // "that's everything I know about": now the run is allowed to finish
```

## The life of a unit

```mermaid
stateDiagram-v2
    direction LR
    [*] --> Registered: run->dispatch()<br/>SADD, before the push
    Registered --> Queued: job pushed
    Queued --> Running: a worker picks it up
    Running --> Queued: exception with tries left,<br/>release(), rate limit
    Running --> Released: JobProcessed<br/>(success)
    Running --> Released: JobFailed<br/>(final failure)
    Released --> [*]: release.lua<br/>last unit + sealed ⇒ finish, once

    note right of Running
        Units discovered here are registered
        while this unit still holds the run open.
    end note
```

A run starts with one implicit unit, the **seal**. `seal()` releases it. The run finishes when the last unit is released, which can be the seal itself. Exactly one process gets to observe that moment, and that process dispatches the callback.

## Installation

```bash
composer require iany00/laravel-work-registry
```

Requires PHP 8.3+, Laravel 12 or 13, and Redis (phpredis or predis). Laravel 11 is not supported: its security support ended in March 2026. Optionally publish the config:

```bash
php artisan vendor:publish --tag=work-registry-config
```

## Usage

### 1. Orchestrator: start, dispatch, seal

```php
use Iany00\WorkRegistry\Facades\WorkRegistry;

$run = WorkRegistry::start('catalog-sync', meta: ['marketplace' => $marketplace->id])
    ->onComplete(new NotifySyncFinished($marketplace))              // no unit failed
    ->onCompleteWithErrors(new NotifySyncPartiallyFailed($marketplace)); // at least one failed

foreach ($marketplace->stores as $store) {
    $run->dispatch(new ImportStorePage($store, page: 1));
}

$run->seal();
```

Callbacks are ordinary queued jobs. Attach them before `seal()`. The decision to send one is taken exactly once. Only the callback matching the outcome is queued, by the process that finished the run. A callback that implements `RunAware` (via the `InteractsWithRun` trait) receives the run, so it can read `$this->run()->progress()`. A callback that implements `ShouldBeEncrypted` is stored encrypted.

### 2. Units: jobs with an identity

```php
use Iany00\WorkRegistry\Contracts\TrackedUnit;
use Iany00\WorkRegistry\Tracked;

class ImportStorePage implements ShouldQueue, TrackedUnit
{
    use Queueable, Tracked; // Tracked brings $this->run() and the cancellation middleware

    public function __construct(public Store $store, public int $page) {}

    public function unitId(): string { return "store-{$this->store->id}:page-{$this->page}"; }

    public function bucket(): string { return 'products'; }

    public function handle(MarketplaceApi $api): void
    {
        $page = $api->products($this->store, $this->page);

        if ($page->hasNext()) {
            // Registered now, while this unit still holds the run open.
            $this->run()->dispatch(new self($this->store, $this->page + 1));
        }

        foreach ($page->items() as $item) {
            Product::upsertFrom($item);
            $this->run()->markProcessed('products', $item->id); // true only the first time
        }
    }
}
```

- **Same `unitId()` = same unit.** While a unit is pending, dispatching it again returns `false` and pushes nothing. With `app.debug` on, it also logs a warning.
- **`markProcessed()`** counts an object once per run, so progress stays right when a page is retried or two pages overlap.
- **Release only happens on the final outcome.** It is driven by the `JobProcessed` / `JobFailed` queue events, not by `try/finally` in the job. A retry, a `release()` or a rate limit keeps the unit pending.

### 3. Read it from anywhere

```php
$run = WorkRegistry::find($id);

$run->status();       // RunStatus::Running | Sealed | Completed | CompletedWithErrors | Cancelled
$run->progress();     // ['processed' => 1830, 'pending' => ['images' => 12, 'products' => 4], 'completed' => 412, 'failed' => 2]
$run->pendingUnits(); // ['products' => ['store-501:page-7', ...]]: the exact list, not just a number
$run->cancel();       // queued units skip their work; the run finishes as `cancelled`, no callbacks
```

Events for broadcasting or persisting history: `RunStarted`, `UnitCompleted`, `UnitFailed`, `RunFinished` (fired by the one process that finished the run, with the final `RunState`) and `RunCancelled`. A listener that throws cannot stop the run from finishing or the callback from being queued: the exception still surfaces, after both.

### 4. A run that seems stuck

```text
$ php artisan work-registry:inspect 01ma2ca4nqky90azemwyyqpnbe --limit=2

  Run catalog-sync ................................ 01ma2ca4nqky90azemwyyqpnbe
  Status .............................................................. sealed
  Started ............................... 2026-12-17 16:10:37 (12 minutes ago)
  Sealed ................................................. 2026-12-17 16:10:37
  Finished ................................................................. -
  Units .............. 538 registered · 530 completed · 4 failed · 4 pending
  Processed objects .................................................... 18301

+----------+---------+------------------+
| Bucket   | Pending | Units            |
+----------+---------+------------------+
| images   | 1       | product-88       |
| products | 3       | store-501:page-7 |
|          |         | store-733:page-2 |
|          |         | … 1 more         |
+----------+---------+------------------+
```

If a unit's job is gone for good (deleted from the queue by hand, or lost in a failed push), release it yourself. The run finishes if it was the last unit:

```bash
php artisan work-registry:release 01ma2ca4nqky90azemwyyqpnbe products store-501:page-7 --failed
```

`inspect` also flags a finished run whose callback never reached the queue.

Every write refreshes the run's TTL (24 h by default). A run whose workers all died eventually expires instead of leaking keys.

## When to use `Bus::batch()` instead

If you know all your jobs up front and want "send these 100 jobs, tell me when they're done", use [Laravel's job batching](https://laravel.com/docs/queues#job-batching). It is built in and it is enough.

This package is for the other case:

| | `Bus::batch()` | `laravel-work-registry` |
|---|---|---|
| Storage | `job_batches` table, one row update per job | Redis, one Lua script per event, no locks |
| Unit of work | a job | a **unit with an identity**, idempotent |
| Work discovered while running | `$this->batch()->add()` | `$this->run()->dispatch()`, with the seal invariant |
| What is left? | a number (`pending_jobs`) | the **exact list**, per bucket |
| Progress under retries / duplicates | counts jobs | counts objects, once (`markProcessed`) |
| Redis Cluster | n/a | every key of a run shares the `{runId}` hash tag |

## How it guarantees exactly-once

Without a coordinator, a naive registry (a set of pending jobs, checked after each removal) fails in three ways. The [regression tests](tests/Feature/WhyTheInvariantsExistTest.php) replay each failure step by step:

1. **Finishing early.** A unit is removed before the unit it discovered is added, so for an instant everything looks done. The same happens when the first job finishes before the orchestrator has dispatched the second.
2. **Finishing twice.** Two workers remove the last two units at the same time. Both check, both see "empty", and both send the notification.
3. **Hanging forever.** A job dies without removing its unit, or a duplicate delivery removes the wrong count.

Four invariants close those gaps:

| Invariant | Where |
|---|---|
| **Register before dispatch.** A unit is in the registry before its job can run, and a parent discovers its children inside `handle()`. It is only released by `JobProcessed`, after `handle()` returns, so the parent holds the run open while it registers them. If a push throws, the unit stays pending: the job may already be on the queue. | `Registry::dispatchUnit()`, `Queue\ReleaseUnits` |
| **The seal.** The run is created holding an implicit unit. No interleaving of fast workers can drain it before the orchestrator says it is done. | [`create.lua`](resources/lua/create.lua) |
| **Remove + check + finish is one atomic step.** `SREM` the unit, decrement the counter, and if it hits zero, `HSETNX finalized_at`. Only the caller that wins the `HSETNX` gets a status back and dispatches the callback. | [`release.lua`](resources/lua/release.lua) |
| **Units have identities.** Releasing a unit that is not pending (duplicate delivery, a second event) is a no-op, so the counter can never be decremented twice. | [`release.lua`](resources/lua/release.lua) |

The script that finishes the run also returns the run's final state in the same reply. The callback is therefore queued from that snapshot, not from a second read that a purge or an expiry could beat.

All keys of a run (`work-registry:{runId}:run|units|processed`) share the `{runId}` hash tag, and every script declares every key it touches. That is what Redis Cluster requires, and there is no `SCAN`. The test suite runs on a single Redis node, not on a cluster. The buckets live as fields in the run hash, so there is no extra key to keep in sync.

### Proved, not just claimed

The [concurrency test](tests/Concurrency/WorkersTest.php) starts **8 real `queue:work` processes** on a deterministic tree of about 500 units discovered on the fly. Delays are random, about 5% of units fail permanently and about 10% of the leaf units fail once and are retried. Object ids overlap. The test asserts:

- the completion callback ran **exactly once**,
- `registered`, `completed`, `failed` and `processed` match the values computed in advance,
- **no key is left** after cleanup.

CI runs it 20 times with 20 different seeds. Two more tests back it up:

- **A SIGKILLed worker.** A worker is killed with SIGKILL *inside* a unit's `handle()`. The queue redelivers the unit after `retry_after`, and the run still finishes exactly once, with exact counts.
- **A 16-process race.** 16 processes release the last 16 units at the same instant. Exactly one finishes the run, every time; the naive remove-then-check version finishes it several times.

## Testing your application

```php
use Iany00\WorkRegistry\Facades\WorkRegistry;

$fake = WorkRegistry::fake(); // in memory, nothing is queued

(new StartCatalogSync($marketplace))->handle();

$fake->assertStarted('catalog-sync');
$fake->assertDispatchedUnit('products', 'store-501:page-1');
$fake->assertSealed();

$fake->drain(); // run the recorded units, and everything they discover, in process

$fake->assertCompleted();
$fake->assertProcessedCount(1830, bucket: 'products');
$fake->assertCallbackDispatched(NotifySyncFinished::class);
```

The fake uses an in-memory store that passes the same contract tests as the Lua scripts.

## Configuration

| Key | Default | |
|---|---|---|
| `connection` | `default` | Redis connection from `config/database.php` |
| `prefix` | `work-registry:` | key prefix |
| `ttl` | `86400` | seconds a run lives without activity; refreshed by every write |
| `retain_finished_for` | `3600` | seconds a finished run stays readable |

## Good to know

- **Callbacks are decided exactly once and queued at most once.** If the finishing process dies between the Lua script and the dispatch, or the callback cannot be queued (for example, its model was deleted), the run still shows `completed`. `inspect` then reports the callback as *never dispatched*. v0.1 does not re-drive it.
- **The TTL must outlast your longest outage.** A run whose keys expired is gone. Its queued units then skip their work and log a warning.
- **`retry_after` must exceed your longest unit.** Otherwise the queue delivers a still-running job a second time. Units are idempotent, so the run is not corrupted, but the work is done twice.
- **Rate limiting:** use Laravel's `RateLimited` / `ThrottlesExceptions` middleware. A released job keeps its unit pending. If your job defines `middleware()`, merge in `...$this->trackedMiddleware()`.
- **Don't dispatch units inside a database transaction that may roll back** (`afterCommit`). The unit would be registered but its job never pushed. Release it with `work-registry:release`, or wait for the TTL.
- **Persist the run id.** An orchestrator that is itself a retried job starts a new run on every attempt.
- Only units dispatched with `$run->dispatch()` are tracked: not chained jobs, and not `Bus::batch()` jobs.
- `ShouldBeUnique` is not needed. Unit identity already deduplicates, and units are pushed straight to the queue.
- Use a Redis connection without the `serializer` / `compression` options, and `maxmemory-policy noeviction`. Run keys carry a TTL, so `volatile-*` policies may evict a live run.
- Retrying a failed job (`queue:retry`) after its run has finished does not reopen the run. If that job dispatches new units, it throws `RunAlreadyFinished`.
- Units of a cancelled run that skip their work are counted as completed.

## Running the tests

### With Docker (nothing else to install)

All you need is Docker. PHP 8.4, phpredis and Redis 7 come in containers. Dependencies live in a Docker volume, so your own `vendor/` is never touched.

```bash
make test                  # unit + feature tests (Pest, real Redis)
make test-concurrency      # 8 queue workers, ~500 units, SIGKILL chaos, 16-process race
make stress SEEDS=20       # the concurrency suite once per seed, like CI
make analyse               # PHPStan, level max
make ci                    # analyse + format-check + test + test-concurrency

make test CLIENT=predis    # on predis instead of phpredis
make test PHP=8.3          # on another PHP version (8.3, 8.4, 8.5)
make help                  # every target
```

Without `make`, use `docker compose run --rm app composer test`. `make down` stops Redis; `make clean` also deletes the dependency volumes.

### With local PHP

```bash
docker run -d --name redis -p 6379:6379 redis:7-alpine

composer test               # unit + feature tests (Pest, real Redis)
composer test:concurrency   # 8 workers, ~500 units; repeat with WORK_REGISTRY_SEED=1..20
composer analyse            # PHPStan, level max
composer format:check       # PHP-CS-Fixer
```

Local runs need the `redis` and `pcntl` extensions. Set `REDIS_CLIENT=predis` to run everything on predis, and `REDIS_PORT` / `REDIS_HOST` for another server. The suite only deletes keys under its own prefix (`wr-test-`).

## License

MIT. See [LICENSE](LICENSE).
