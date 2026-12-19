# FansAPI test task: implementation plan

Goal: a small Laravel 13 profile-fetch service (Scout, Redis, Horizon) that reproduces the upstream incident, fixes it, and proves the recovery with tests, logs and before/after numbers.

Target: about 2.5 hours of work. Weighting: data retrieval 70%, queue recovery and isolation 15%, observability and scaling 15%.

## The main principle

A completed queue job is not proof that a profile was refreshed. Every attempt writes a row to `refresh_attempts` with its actual outcome. The tests, logs, before/after report and stored-data checks all read from that table.

## Data model

**accounts**
- `id`, `name`
- `credential` (encrypted cast, never logged)
- `max_concurrency` (default 2)

**profiles**
- `id`, `account_id`, `username` (unique)
- Profile data: `name`, `about`, `avatar_url`, `header_url`, `posts_count`, `photos_count`, `videos_count`, `likes`, `is_verified`, `joined_at`, `extra` (a small JSON subset; the raw body is never stored)
- `revision` (the last accepted upstream revision)
- `last_attempt_at`, `last_success_at`
- `last_failure_at`, `last_failure_reason`, `consecutive_failures`
- `next_refresh_at`, `refresh_pending_since`

**refresh_attempts**
- `profile_id`, `account_id`, `job_uuid`, `attempt_no`
- `outcome`, one of: `success`, `stale_revision`, `duplicate`, `rate_limited`, `server_error`, `timeout`, `malformed`, `permanent`, `deferred`
- `http_status`, `revision`, `duration_ms`, `error`, `created_at`

## Design

### Rules
- **Parse at the boundary.** Raw upstream JSON never gets past the parser. Everything after it works with typed DTOs, so no code reads array keys with silent defaults (that was the original bug).
- **Thin job, logic in actions.** The queue job only wires context, middleware and retry decisions. The refresh logic is a plain class that can be tested without a queue.
- **Each class does one thing.** Fetching, parsing, deciding retries, writing and logging are separate, so each failure case has one place to test.
- **No new pattern without a reason.** Every pattern below solves a specific problem in this task. There's no repository wrapper around Eloquent, and no event bus.

### Patterns and where they're used

| Pattern | Where | Why |
|---|---|---|
| **Adapter** behind a contract | `Contracts\ProfileSource`, implemented by `Sources\FakeUpstreamSource` and `Sources\OnlyFansSource` | The fake upstream and the real OnlyFans API differ in URL, headers and signing. The rest of the app depends only on `fetch(username): FetchResponse`. Bound in `AppServiceProvider`, chosen by config. |
| **Strategy** | `Contracts\RefreshHandler`, implemented by `Refresh\LegacyRefreshHandler` (the broken one) and `Refresh\RefreshProfile` (the fix) | The same job and workload run against either handler via `REFRESH_HANDLER=legacy\|fixed`. This gives a fair before/after comparison with no code change. |
| **Strategy (format readers)** | `Parsing\Formats\TopLevelFormat` and `Parsing\Formats\NestedProfileFormat`, tried in order by `ProfileResponseParser` | Upstream changed format once and may again. A new format means adding one class, not editing conditionals. Each reader says whether it `supports()` the payload. |
| **Action** (single-purpose service) | `Refresh\RefreshProfile`, `Scheduling\DispatchDueProfiles` | The business logic lives outside the job, so it's easy to unit-test and to call from the crash-replay test. |
| **Policy** | `Queue\RetryPolicy` turns a `FailureKind` and attempt number into a `RetryDecision` | All retry, backoff and jitter rules sit in one pure, testable class instead of being spread across `catch` blocks. |
| **Job middleware** (chain of responsibility) | `Queue\Middleware\AccountCooldown`, `Queue\Middleware\AccountConcurrencyLimit` (Redis funnel), plus Laravel's `WithoutOverlapping` | Account isolation sits around the job, not inside it, and each guard can be tested and reordered separately. |
| **Exception hierarchy** | `Exceptions\UpstreamException`, with subclasses `RateLimited`, `ServerError`, `UpstreamTimeout`, `PermanentFailure` and `MalformedResponse`. Each subclass returns its `FailureKind`. | The source and parser throw typed failures. The policy maps them to decisions, and nothing has to check status codes in two places. |
| **Conditional write** (optimistic concurrency) | `Persistence\ProfileWriter` | Writes are `WHERE revision < :rev`, so the ordering guarantee lives in the database, not in timing or locks. |

### DTOs and value types
Plain `final readonly class` objects (PHP 8.5). There's no DTO library, since the needs are small and plain classes are easy to explain.

| Type | Kind | Fields / purpose |
|---|---|---|
| `Data\FetchResponse` | DTO | `status`, `body` (size-capped string), `durationMs`, `headers` (allow-listed). This is the source's only output. |
| `Data\ProfileData` | DTO | `username`, `revision`, `likes`, `name`, `about`, `avatarUrl`, `headerUrl`, `postsCount`, `photosCount`, `videosCount`, `isVerified`, `joinedAt`. It can only be built by the parser, and the constructor checks the invariants (`likes >= 0`, `revision > 0`). |
| `Data\RefreshContext` | DTO | `accountId`, `profileId`, `username`, `jobUuid`, `attempt`. Built once per attempt and passed to every log line. It holds no secrets. |
| `Data\RetryDecision` | DTO | `action` (`release\|fail`), `delaySeconds`, `accountCooldownSeconds`, `reason`. |
| `Data\WriteResult` | DTO | `outcome` (`applied\|duplicate\|stale_revision`), `storedRevision`. |
| `Data\WorkloadReport` | DTO | Per-account successes, attempts, attempts per success, oldest-wait age and data checks. The report command renders it. |
| `Enums\RefreshOutcome` | backed enum | `success`, `duplicate`, `stale_revision`, `rate_limited`, `server_error`, `timeout`, `malformed`, `permanent`, `deferred`. Stored in `refresh_attempts.outcome`. |
| `Enums\FailureKind` | backed enum | `rate_limited`, `server_error`, `timeout`, `malformed`, `permanent`, each with an `isRetryable()` method. |
| `Enums\RefreshTier` | backed enum | `Daily` (24h) and `Every72h`, with `forLikes(int $likes)` (`> 100000` gives Daily). This keeps the 100,000 boundary in one place. |

### Folder layout
```
app/
  Contracts/        ProfileSource, RefreshHandler
  Data/             FetchResponse, ProfileData, RefreshContext, RetryDecision, WriteResult, WorkloadReport
  Enums/            RefreshOutcome, FailureKind, RefreshTier
  Exceptions/Upstream/  UpstreamException + subclasses
  Sources/          FakeUpstreamSource, OnlyFansSource
  Parsing/          ProfileResponseParser, Formats/{TopLevelFormat, NestedProfileFormat}
  Refresh/          RefreshProfile, LegacyRefreshHandler
  Persistence/      ProfileWriter, AttemptRecorder
  Queue/            RetryPolicy, Middleware/{AccountCooldown, AccountConcurrencyLimit}
  Scheduling/       DispatchDueProfiles
  Jobs/             RefreshProfileJob
  Models/           Account, Profile, RefreshAttempt
  Http/Controllers/ FakeUpstreamController
  Console/Commands/ DispatchDue, WorkloadRun, WorkloadReport
```

### How a refresh flows
```
RefreshProfileJob
  → middleware: WithoutOverlapping(profile) → AccountCooldown → AccountConcurrencyLimit
  → RefreshHandler (RefreshProfile)
      ProfileSource::fetch()            → FetchResponse | throws UpstreamException
      ProfileResponseParser::parse()    → ProfileData   | throws MalformedResponse
      ProfileWriter::apply()            → WriteResult (applied / duplicate / stale_revision)
      AttemptRecorder::record()         → refresh_attempts row + structured log
  ← on UpstreamException: RetryPolicy::decide() → RetryDecision → release(delay) / fail() + account cooldown
```

## Steps

### 0. Setup (10 min)
- Everything runs in containers with Laravel Sail. Nothing depends on the host's PHP, database or Redis.
  - `laravel.test`: Sail PHP 8.5 runtime, `php artisan serve` with `PHP_CLI_SERVER_WORKERS=8` (it serves the app and the fake upstream)
  - `horizon`: same image, `php artisan horizon`
  - `scheduler`: same image, `php artisan schedule:work`
  - `pgsql`: Postgres 18. Concurrent workers need a real database; SQLite would fail with "database is locked".
  - `redis`: Redis 8, client `phpredis` (built into the Sail image)
- Host ports: app on 80, Postgres on 55432, Redis on 6380 (the host already uses 5432 and 6379).
- Run `git init`. Commit the clean install.
- Horizon supervisors: a `refresh` queue (4 processes) and a `scout` queue (1 process).

### 1. Fake upstream (15 min)
- Route: `GET /fake-upstream/users/{username}`. Its behaviour is driven by a scenario stored in Redis for each username.
- Scenarios:
  - `old`: `{likes: 120000, revision: 10}`
  - `new`: `{profile: {likes: 121000}, revision: 11}`
  - `429`: no Retry-After header, for N requests or T seconds
  - `500`: empty body
  - `slow`: responds after the client timeout, to force a timeout
  - malformed: missing likes, negative likes, `"abc"`, explicit `0` (which is valid)
- Serve it with `PHP_CLI_SERVER_WORKERS=8 php artisan serve`, so requests run in parallel and timeouts are real.
- Copy the same JSON into `tests/Fixtures/upstream/*.json` and use it with `Http::fake` in the tests.

### 2. Reproduce with the broken handler (15 min): its own commit
- `LegacyRefreshHandler`:
  - reads top-level `likes`, defaulting to `0`
  - always marks the refresh as successful and overwrites the stored data
- Selected with `REFRESH_HANDLER=legacy|fixed`, so the same workload runs against both versions.
- Failing tests, run and saved to `evidence/before-tests.txt`:
  1. New-format response: likes are stored as 0 and the refresh counts as a success.
  2. HTTP 500 with an empty body: the valid profile data is wiped and counted as a success.
  3. Revision 11 is accepted, then revision 10 arrives late and overwrites it.
  4. The same job runs twice: two success rows and no duplicate detection.
- Commit as `repro: legacy handler + failing regression tests`.

### 3. Protect the data (35 min): 70% of the grade
- `ProfileResponseParser` returns a `ProfileData` DTO or throws `MalformedResponse`:
  - `likes` is read from the top level (`TopLevelFormat`) or from `profile.likes` (`NestedProfileFormat`)
  - a missing `likes` is invalid
  - `likes` must be an integer of 0 or more; negative values, floats and strings are rejected
  - `revision` is required and must be a positive integer
- `ProfileWriter` makes an atomic conditional update and returns a `WriteResult`:
  ```sql
  UPDATE profiles SET ..., revision = :rev, last_success_at = now()
  WHERE id = :id AND (revision IS NULL OR revision < :rev)
  ```
  - 0 rows affected and the stored revision is equal: outcome `duplicate`
  - 0 rows affected and the stored revision is newer: outcome `stale_revision`
  - neither case changes data
- Profiles are created with a unique index plus `upsert`/`firstOrCreate`, catching the unique-key violation, so concurrent jobs can't create duplicates.
- Failures only set `last_attempt_at`, `last_failure_*` and `consecutive_failures`. The last valid data is never touched.
- Scheduler, `profiles:dispatch-due`, runs every minute:
  - finds due rows with `lazyById` in chunks, so memory stays flat
  - claims each one atomically (`UPDATE ... SET refresh_pending_since = now() WHERE id = ? AND refresh_pending_since IS NULL`) and dispatches only the profiles it claimed
  - a pending claim older than 1 hour counts as stale and can be claimed again
  - `ShouldBeUnique` (uniqueId = profile id) is a second guard
  - the next refresh is 24h away when `likes > 100000`, otherwise 72h (exactly 100,000 is in the 72h group)
- Tests (all must pass):
  - both response formats; the boundary at exactly 100,000
  - missing, zero, negative and non-numeric likes
  - 429, 500, timeout and malformed responses leave the data unchanged and count as failures
  - a duplicate run is a no-op
  - an older revision arriving last is rejected
  - concurrent creation produces a single profile
  - the scheduler doesn't dispatch profiles that are already pending

### 4. Keep the queue moving (30 min)

| Failure | Classified as | Handling |
|---|---|---|
| 429 (no Retry-After) | `rate_limited` | Release with full jitter, `random(0, min(cap, base·2^n))`. Set an account cooldown key in Redis with a jittered TTL. |
| 500 / empty body | `server_error` | Release with exponential backoff and jitter |
| Timeout / connection error | `timeout` | Release with backoff |
| 401 / 403 / 404 | `permanent` | `fail()` with no retry |
| Malformed body | `malformed` | `fail()` with no retry, logged at error level as a probable upstream format change |

- Retry limits: `tries = 8`, `retryUntil = now + 15 min`, `maxExceptions = 3`.
- Account isolation:
  - `Redis::funnel("account:{id}")->limit(max_concurrency)`: one account can occupy at most K of the M workers. Jobs that don't get a slot are released quickly with a short delay and recorded as `deferred`.
  - While an account is in cooldown, its jobs defer without calling upstream. This stops the retry storm.
- Timeouts must nest:
  `HTTP timeout 5s < job $timeout 20s ≤ Horizon supervisor timeout 20s < redis retry_after 60s`
  - If `retry_after` were less than the job runtime, Redis would hand the same job to a second worker while the first was still running.
  - Guards: `WithoutOverlapping("profile:{id}")->expireAfter(60)`. The revision check makes a double run harmless even if one gets through.
- Logging: a `refresh` channel writing JSON lines. `Log::withContext` adds `account_id`, `profile_id`, `username`, `job_uuid`, `attempt`, `outcome`, `http_status`, `revision`, `duration_ms` and `delay` to every line. Credentials are never logged, and the HTTP client logs contain no headers.

### 5. Workload, crash replay and report (25 min)
- `workload:run --mode=legacy|fixed`:
  - **Account A (busy):** 30 profile jobs. The upstream returns 429 for the first 10 seconds, then serves valid new-format responses.
  - **Account B (healthy):** 15 profile jobs, always valid.
  - 4 workers. The counts and timings are written to the README.
- A sampler records the age of the oldest waiting job every second (from `pushedAt` in the payload at the head of the Redis queue).
- `workload:report` shows, for each account: successful refreshes, attempts per success, the maximum and final oldest-job age, and stored-data checks (likes = 121000, revision = 11, no zeroed rows, no duplicate rows).
- Crash replay:
  - Deterministic test: run the job, then run the same payload again after its DB write. The second run is recorded as `duplicate` and the data doesn't change.
  - Manual run: with `CRASH_AFTER_WRITE=1` the worker sleeps after its write, then gets `kill -9`. After `retry_after` the job is reserved again and the result must be `duplicate`.
  - What this doesn't prove: a crash in the middle of the DB transaction, the network splitting between the app and Redis, Redis failover, or a lost acknowledgement under a real OOM kill. The README will say so.
- Save the results to `evidence/before-workload.txt` and `evidence/after-workload.txt`.

### 6. Real profile, Scout and docs (25 min)
- `OnlyFansProfileSource` for `madison420ivy`:
  - same interface as the fake upstream
  - streamed response with a 1 MB body cap; only the needed fields are decoded
  - signing headers and cookie come from `.env`
  - the live fetch is attempted once and the result is documented honestly. The `/api2/v2/users/{u}` endpoint needs signed requests.
- `Profile` uses `Searchable` with the Scout database driver, indexing `username`, `name` and `about`. Indexing is queued on `scout`.
- Memory: lazy cursors, no raw bodies stored, Horizon `memory` limit and `maxJobs`.
- `README.md`: the failure, evidence, fix, before/after table, remaining limits, time spent, production plan (first 15 minutes, rollout, rollback triggers, verifying recovery), and the 50M/day scaling section.
- `AI.md`: tools used, what was checked, incorrect suggestions caught, what wasn't verified.
- Package `Firstname_Lastname.zip` with source, lockfiles, fixtures, tests and evidence, excluding `vendor/` and `.env`.

## Scaling section (README) outline
- Measure: peak arrivals compared with the 579/s average, the job duration distribution (p50/p99), concurrency (≈ arrival rate × duration), retry amplification (attempts per success, especially during 429 storms), DB write QPS and lock waits, Redis memory and ops/s, upstream limits per account and IP, and the size distribution of the largest accounts.
- Likely first bottleneck: one DB write per job plus retry amplification, then single-node Redis (one hot queue list, funnel keys).
- First change: shard queues by account hash across Redis instances or a cluster. Make retries cheaper: defer whole accounts in the scheduler instead of releasing each job. Batch attempt-log inserts.

## Open decisions
- [x] Containerised with Sail: PHP 8.5, Postgres 18, Redis 8
- [ ] Credentials or signing for the live OnlyFans fetch, if available

## Time log
| Step | Planned | Actual |
|---|---|---|
| 0 Setup | 10m | |
| 1 Fake upstream | 15m | |
| 2 Repro | 15m | |
| 3 Data protection | 35m | |
| 4 Queue | 30m | |
| 5 Workload/report | 25m | |
| 6 Real source/docs | 25m | |
