# Changelog

All notable changes to this project will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [8.2.0] - unreleased

### Added

- Bundle config option `norvutec_cron_manager.max_output_bytes` (int, min 0,
  default `65536` = 64 KiB per stream). Both `output` and `error` streams are
  truncated UTF-8-safely during streaming in `cron-manager:run` and before
  persisting in `CronJobHistoryRepository::save()`, with a truncation notice
  appended when bytes are omitted.
- Unit tests for stream truncation, DBAL save-failure fallback, `isOnDue()`
  window rules (`FAILED` & stale `RUNNING`), configuration defaults/validation,
  and `CronManagerRunCommand` bounded streaming / failure handling.

### Fixed

- `CronJobHistoryRepository::save()` now guarantees that a failed persist/flush
  (e.g. MySQL 1153 `max_allowed_packet` / 2006 `server has gone away`) still
  sets `exitAt` and `CronJobStatus::FAILED`, reconnects the DBAL connection,
  persists a compact fallback `UPDATE` in `cronjob_history`, and resets a
  closed `EntityManager`.
- `CronManagerService::isOnDue()` now treats `FAILED` runs in the current due
  window as completed for that window (no immediate restart loop) and guards
  against hanging `RUNNING` entries (`exitAt IS NULL`): entries in the current
  window or younger than `max(ceil(run_lock_ttl), job timeout)` block restarts,
  while older entries from previous windows are treated as stale so jobs
  recover automatically without manual DB cleanup.
- `CronManagerService::findNextCronjobForExecution()` no longer bypasses
  `isOnDue()` for jobs without prior completed runs, preventing a stuck initial
  `RUNNING` entry from triggering endless restarts.
- `CronJobHistoryRepository::getCurrentRunning()` now orders by `runAt DESC,
  id DESC` so the latest open entry is returned deterministically.

## [8.1.2] - unreleased

### Fixed

- Job locks (`cronmanager:job:<tag>`) are now held for the full run lifetime.
  Previously `claimRunLock()` created a lock with `autoRelease: true` without
  storing the instance, so the lock was released as soon as the method returned.
  Parallel `cron-manager:run` processes could therefore select the same due job.
  The acquired `Lock` instance is kept until `releaseRunLock()`; `autoRelease` is
  `false`. On process crash the lock expires via TTL (default **300** seconds,
  configurable as `norvutec_cron_manager.run_lock_ttl`).

### Added

- Bundle config option `norvutec_cron_manager.run_lock_ttl` (float, seconds, min 1,
  default 300). Should be greater than each job's process timeout (default 60s).
- Optional `timeout` parameter on `#[Cronjob]` (seconds, `int`, nullable).
  `null`/omitted keeps the previous default of **60** seconds in
  `cron-manager:run`; `0` disables the Symfony `Process` timeout. The value is
  carried via `CronjobDefinition` (attribute registration, no DB persistence).
- Unit tests covering parallel claims, reclaim after release, and lock retention
  across `claimRunLock()` return.
- Unit tests for `#[Cronjob]` timeout defaults and `CronjobDefinition` exposure.

## [8.1.1] - previous

- Prior release on `master` (see git history).
