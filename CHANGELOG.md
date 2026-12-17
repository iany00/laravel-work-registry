# Changelog

## v0.1.0 — 2026-12-18

First release.

- Runs with an implicit seal unit: `WorkRegistry::start()`, `$run->dispatch()`, `$run->seal()`.
- Units with an identity (`TrackedUnit` + `Tracked`), deduplicated while pending.
- Exactly-once completion through atomic Lua scripts; `onComplete()` / `onCompleteWithErrors()` callbacks.
- Units released on their final outcome only, through `JobProcessed` / `JobFailed`.
- `markProcessed()` for progress that stays exact under retries and duplicates.
- Cancellation, with a job middleware that skips the work of cancelled runs.
- Events: `RunStarted`, `UnitCompleted`, `UnitFailed`, `RunFinished`, `RunCancelled`.
- `work-registry:inspect` and `work-registry:release` commands.
- `WorkRegistry::fake()` with `drain()` and assertions.
- Redis Cluster compatible keys (`{runId}` hash tag), TTL refreshed on every write.
- phpredis and predis.
- Laravel 12 and 13 (Laravel 11's security support ended in March 2026).
