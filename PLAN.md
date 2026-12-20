# FansAPI test task: implementation plan

Goal: a small Laravel 13 profile-fetch service (Scout, Redis, Horizon) that reproduces the upstream incident, fixes it, and proves the recovery with tests, logs and before/after numbers.

Target: about 2.5 hours of work after setup. Weighting: data retrieval 70%, queue recovery and isolation 15%, observability and scaling 15%.

## The main principle

A completed queue job is not proof that a profile was refreshed. Every upstream call writes a row to `refresh_attempts` with its real outcome. Reports always show two figures:
- **claimed** successes: what the handler recorded
- **verified** successes: the stored `likes` and `revision` match the expected upstream values

The tests, logs, before/after report and stored-data checks all read from `refresh_attempts` and `profiles`.

## Assumptions (to restate in the README)
- An **account** is the upstream identity (credentials and rate-limit bucket) used to fetch profiles. Rate limits and isolation apply per account.
- Each `username` is tracked by one account, so `profiles.username` is unique across all accounts.
- An **attempt** is one upstream HTTP call. Jobs that are held back by the account cooldown, the concurrency cap or the overlap lock are counted as `deferrals`. They are not attempts.
- `likes` must be a JSON integer of 0 or more. Numeric strings such as `"121000"` are rejected as malformed. This is a deliberate strict choice and has a test.
- When a payload has both top-level `likes` and `profile.likes`: if they agree, the value is accepted; if they disagree, the payload is rejected as malformed.

## Data model

**accounts**
- `id`, `name`
- `credential` (encrypted cast, never logged)
- `max_concurrency` (default 2)
- `paused_until`, `pause_reason` (set when upstream returns 401 or 403 for the account)

**profiles**
- `id`, `account_id`, `username` (unique)
- Profile data: `name`, `about`, `avatar_url`, `header_url`, `posts_count`, `photos_count`, `videos_count`, `likes` (bigint), `is_verified`, `joined_at`, `extra` (an allow-listed JSON subset; the raw body is never stored)
- `revision` (bigint, the last accepted upstream revision)
- `last_attempt_at`, `last_success_at`
- `last_failure_at`, `last_failure_reason`, `consecutive_failures`
- `next_refresh_at`, `refresh_pending_since`

**refresh_attempts** (one row per upstream call)
- `profile_id`, `account_id`, `job_uuid`, `attempt_no`
- `outcome`, one of: `success`, `duplicate`, `stale_revision`, `rate_limited`, `server_error`, `timeout`, `malformed`, `permanent`
- `handler` (`legacy` or `fixed`), `http_status`, `revision`, `likes`, `duration_ms`, `peak_memory_kb`, `error`, `created_at`

**Deferrals** are counted in Redis (`metrics:deferrals:{account}`) and in logs, not in this table, so the attempt ratio isn't skewed.

## Design

### Rules
- **Parse at the boundary.** Raw upstream JSON never gets past the parser. Everything after it works with typed DTOs, so no code reads array keys with silent defaults (that was the original bug).
- **Thin job, logic in actions.** The queue job only wires context, middleware and retry decisions. The refresh logic is a plain class that can be tested without a queue.
- **Each class does one thing.** Fetching, parsing, deciding retries, writing and logging are separate, so each failure case has one place to test.
- **No new pattern without a reason.** Every pattern below solves a specific problem in this task. There's no repository wrapper around Eloquent, and no event bus.

### Patterns and where they're used

| Pattern | Where | Why |
|---|---|---|
| **Adapter** behind a contract | `Contracts\ProfileSource`, implemented by `Sources\FakeUpstreamSource` and `Sources\OnlyFansSource` | The fake upstream and the real OnlyFans API differ in URL, headers, signing and how revisions work. The rest of the app depends only on `fetch(username): FetchResponse`. Bound in `AppServiceProvider`, chosen by config. |
| **Strategy** | `Contracts\RefreshHandler`, implemented by `Refresh\LegacyRefreshHandler` (the broken one) and `Refresh\RefreshProfile` (the fix) | The same job and workload run against either handler via `REFRESH_HANDLER=legacy\|fixed`. This gives a fair before/after comparison with no code change. |
| **Strategy (format readers)** | `Parsing\Formats\NestedProfileFormat`, `TopLevelFormat` and `OnlyFansFormat` (which reads `favoritedCount`), tried in order by `ProfileResponseParser` | Upstream changed format once and may again. A new format means adding one class, not editing conditionals. Each reader says whether it `supports()` the payload. |
| **Action** (single-purpose service) | `Refresh\RefreshProfile`, `Scheduling\DispatchDueProfiles`, `Scheduling\CompleteRefresh` | The business logic lives outside the job, so it's easy to unit-test and to call from the crash-replay test. |
| **Policy** | `Queue\RetryPolicy` turns a `FailureKind` and the number of upstream attempts so far into a `RetryDecision` | All retry, backoff and jitter rules sit in one pure, testable class instead of being spread across `catch` blocks. |
| **Job middleware** (chain of responsibility) | Laravel's `WithoutOverlapping`, then `Queue\Middleware\AccountGate` (pause and cooldown), then `Queue\Middleware\AccountConcurrencyLimit` (Redis funnel), then `Queue\Middleware\WithLogContext` | Account isolation sits around the job, not inside it, and each guard can be tested and reordered separately. |
| **Exception hierarchy** | `Exceptions\Upstream\UpstreamException`, with subclasses `RateLimited`, `ServerError`, `UpstreamTimeout`, `PermanentFailure`, `AccountUnauthorized` and `MalformedResponse`. Each subclass returns its `FailureKind`. | The source and parser throw typed failures. The policy maps them to decisions, and nothing has to check status codes in two places. |
| **Conditional write** (optimistic concurrency) | `Persistence\ProfileWriter` | Writes are `WHERE revision < :rev`, so the ordering guarantee lives in the database, not in timing or locks. |

### DTOs and value types
Plain `final readonly class` objects (PHP 8.5). There's no DTO library, since the needs are small and plain classes are easy to explain.

| Type | Kind | Fields / purpose |
|---|---|---|
| `Data\FetchResponse` | DTO | `status`, `body` (capped at 1 MB), `durationMs`, `headers` (allow-listed), `observedRevision` (for sources with no upstream revision; see step 2). This is the source's only output. |
| `Data\ProfileData` | DTO | `username`, `revision`, `likes`, `name`, `about`, `avatarUrl`, `headerUrl`, `postsCount`, `photosCount`, `videosCount`, `isVerified`, `joinedAt`. By convention only the parser builds it. The constructor still checks the invariants (`likes >= 0`, `revision > 0`) as a backstop. |
| `Data\RefreshContext` | DTO | `accountId`, `profileId`, `username`, `jobUuid`, `attempt`, `handler`. Built once per attempt and pushed into Laravel `Context`. It holds no secrets. |
| `Data\RetryDecision` | DTO | `action` (`release`, `fail` or `pause_account`), `delaySeconds`, `accountCooldownSeconds`, `reason`. |
| `Data\WriteResult` | DTO | `outcome` (`applied`, `duplicate` or `stale_revision`), `storedRevision`. |
| `Data\WorkloadReport` | DTO | Per account: claimed and verified successes, upstream attempts, attempts per verified success, deferrals, the highest and final oldest-wait age, peak memory, and data-check results. The report command renders it. |
| `Enums\RefreshOutcome` | backed enum | `success`, `duplicate`, `stale_revision`, `rate_limited`, `server_error`, `timeout`, `malformed`, `permanent`. Stored in `refresh_attempts.outcome`. |
| `Enums\FailureKind` | backed enum | `rate_limited`, `server_error`, `timeout`, `malformed`, `permanent`, `unauthorized`, each with an `isRetryable()` method. |
| `Enums\RefreshTier` | backed enum | `Daily` (24h) and `Every72h`, with `forLikes(int $likes)` (`> 100000` gives Daily). This keeps the 100,000 boundary in one place. |

### Folder layout
```
app/
  Contracts/        ProfileSource, RefreshHandler
  Data/             FetchResponse, ProfileData, RefreshContext, RetryDecision, WriteResult, WorkloadReport
  Enums/            RefreshOutcome, FailureKind, RefreshTier
  Exceptions/Upstream/  UpstreamException + subclasses
  Sources/          FakeUpstreamSource, OnlyFansSource
  Parsing/          ProfileResponseParser, Formats/{NestedProfileFormat, TopLevelFormat, OnlyFansFormat}
  Refresh/          RefreshProfile, LegacyRefreshHandler
  Persistence/      ProfileWriter, AttemptRecorder
  Queue/            RetryPolicy, Middleware/{AccountGate, AccountConcurrencyLimit, WithLogContext}
  Scheduling/       DispatchDueProfiles, CompleteRefresh
  Jobs/             RefreshProfileJob
  Models/           Account, Profile, RefreshAttempt
  Http/Controllers/ FakeUpstreamController   (route only registered in local and testing)
  Console/Commands/ DispatchDue, WorkloadRun, WorkloadReport, QueueSample
```

### How a refresh flows
```
RefreshProfileJob  (tries = 0, retryUntil = +15 min; limit enforced on upstream attempts)
  → middleware: WithoutOverlapping(profile) → AccountGate (paused / cooldown) → AccountConcurrencyLimit → WithLogContext
      (any guard that defers → release(delay), deferral counter +1, no attempt row)
  → RefreshHandler (RefreshProfile)
      ProfileSource::fetch()            → FetchResponse | throws UpstreamException
      ProfileResponseParser::parse()    → ProfileData   | throws MalformedResponse
      ProfileWriter::apply()            → WriteResult (applied / duplicate / stale_revision)
      AttemptRecorder::record()         → refresh_attempts row + structured log
      CompleteRefresh::success()        → clear pending, next_refresh_at = now + tier
  ← on UpstreamException: AttemptRecorder::record(), then RetryPolicy::decide() → RetryDecision
      release(delay) | pause account + release | fail() → CompleteRefresh::failure()
  ← failed() hook (final failure, including retryUntil expiry) → CompleteRefresh::failure()
```

### The pending-claim lifecycle
| Event | `refresh_pending_since` | `next_refresh_at` | Failure fields |
|---|---|---|---|
| Scheduler claims the profile | set to now | unchanged | unchanged |
| Success (`applied`, `duplicate` or `stale_revision`) | cleared | now + tier (24h or 72h, from the stored likes) | `consecutive_failures = 0`; `last_failure_*` kept as history |
| Released for a retry | still set | unchanged | `last_attempt_at` and `last_failure_*` updated |
| Final failure (permanent, malformed, attempt limit reached, `retryUntil` expired) | cleared | now + `min(1h · 2^consecutive_failures, tier)` | `consecutive_failures + 1` |
| Claim never cleared (worker lost) | treated as stale after 1h and can be claimed again | | |

`retryUntil` (15 min) is well below the 1h stale-claim limit, so a live job always finishes before its claim is treated as stale.

## Steps

### 0. Setup (done)
- Everything runs in containers with Laravel Sail. Nothing depends on the host's PHP, database or Redis.
  - `laravel.test`: Sail PHP 8.5 runtime, `php artisan serve` with `PHP_CLI_SERVER_WORKERS=8` (the app and the Horizon dashboard)
  - `upstream`: same image, `php artisan serve` on its own (the fake upstream, reached at `http://upstream`), so its slow and 429 responses don't compete with the app for server workers
  - `horizon`: same image, `php artisan horizon`
  - `scheduler`: same image, `php artisan schedule:work`
  - `pgsql`: Postgres 18. Concurrent workers need a real database; SQLite would fail with "database is locked".
  - `redis`: Redis 8, client `phpredis` (built into the Sail image)
- Host ports: app on 80, Postgres on 55432, Redis on 6380 (the host already uses 5432 and 6379).
- Git repo created and pushed to `origin/main`.
- Tests run against Sail's Postgres `testing` database (already set in `phpunit.xml`), so the conditional update and unique key behave as in production. Tests that cover the funnel, cooldown and overlap locks use Redis database 1 instead of the array cache.

### 1. Fake upstream (15 min)
- Add the `upstream` service to `compose.yaml`.
- Route: `GET /fake-upstream/users/{username}`, registered only in the local and testing environments. Its behaviour is driven by a scenario stored in Redis for each username.
- Scenarios:
  - `old`: `{likes: 120000, revision: 10}`
  - `new`: `{profile: {likes: 121000}, revision: 11}`
  - `429`: no Retry-After header, for N requests or until a given time
  - `500`: empty body
  - `slow`: responds after the client timeout, to force a timeout
  - `401`
  - malformed: missing likes, negative likes, `"abc"`, `"121000"` (a string), `12.5`, both fields with different values, an empty `200`, and an explicit `0` (which is valid)
- Copy the same JSON into `tests/Fixtures/upstream/*.json` and use it with `Http::fake` in the tests.

**Done.** What was built:
- `tests/Fixtures/upstream/*.json` is the single source of fixtures. The fake upstream serves them byte for byte, and the tests read the same files, so there's nothing to copy.
- A scenario is a list of steps, `{"steps": [...]}`, stored in Redis for each username.
  - Each step has `status`, plus at most one of `fixture`, `body` or `json`.
  - Optional keys: `delay_ms`, `headers`, and either `times` (number of requests) or `for_seconds` (time window).
  - A step with neither limit answers every request that reaches it. When all limited steps are used up, the last step repeats.
  - Request counters are atomic `INCR` calls, so they're correct across server processes.
- Classes: `App\FakeUpstream\{ResponseSpec, Scenario, ScenarioStore, Fixtures, FakeUpstreamRoutes}` and `App\Http\Controllers\FakeUpstreamController`.
- The route is registered outside the `web` middleware group (no session, cookies or CSRF), and only when `config('fake_upstream.enabled')` is set. That defaults to the local and testing environments.
- The `upstream` container runs the same image, reached at `FAKE_UPSTREAM_URL=http://upstream`.
- Tests use Redis database 15 (`REDIS_DB` in `phpunit.xml`), so a test run never wipes dev data.
- Evidence: `evidence/step1-red.txt` (24 of 29 failing before implementation) and `evidence/step1-green.txt` (30 of 30 passing).
- Checked over real HTTP from the `horizon` container:
  - 429, 429, then 200, with no Retry-After header
  - 500 with a 0-byte body
  - a 1s client timeout raises `ConnectionException` after 1.0s
  - 4 one-second requests in parallel finish in 1.07s
- Known limit: with 8 requests in parallel, the PHP built-in server spreads them unevenly over its 8 workers (3.2s instead of about 1s). That's fine for 4 Horizon workers; the README should mention it.

### 2. Live-fetch spike (20 min, strictly timeboxed)
70% of the grade is data retrieval, so contact with the real site happens early, not at the end.
- Try `GET https://onlyfans.com/api2/v2/users/madison420ivy` from the container: first with no signing, then with the dynamic-rules signing (`sign`, `time`, `app-token`, `x-bc`, `user-id: 0`) if needed.
- Record exactly what happens (status code, a redacted body shape, headers that would be needed) in `evidence/live-fetch.md`.
- **Revision for the real source:** OnlyFans returns no `revision`. `OnlyFansSource` sets `observedRevision` to the fetch time in epoch milliseconds, which only goes up. The README says this is weaker than a real upstream version: two responses fetched out of order are still ordered by when the request was sent, not by when upstream produced the data.
- **Likes for the real source:** `OnlyFansFormat` maps `favoritedCount` to `likes`, and maps the other profile fields.
- If the spike succeeds, build `OnlyFansSource` fully in step 7. If it's blocked, step 7 builds the adapter against a saved, redacted real response shape and documents the block.

**Done: the spike succeeded.** Details are in `evidence/live-fetch.md`.
- Unsigned requests get `400 "Something went wrong"`. The HTML page has no data.
- Signed guest requests (`user-id: 0`) using the published rules get `200` with a 3,990-byte profile. The likes field is `favoritedCount`, and there's no `revision`.
- Built test-first: `Contracts\RequestSigner`, `Data\SignedHeaders`, `Sources\OnlyFans\{SigningRules, DynamicRulesSigner}`. The tests check the PHP signer against vectors from the Python spike signer that got the `200` responses (`evidence/step2-red.txt`: 23 failing, `evidence/step2-green.txt`: 23 passing).
- The rules file is loaded from `ONLYFANS_RULES_PATH`, is gitignored and is never committed. The signer is bound lazily in `AppServiceProvider`.
- Still to do in step 7: the `OnlyFansSource` adapter. It needs an `x-bc` value for each session, the session cookie from `/init`, the 1 MB body cap, mapping the unsigned-rejection `400` to `unauthorized`, and one live fetch from PHP.

### 3. Reproduce with the broken handler (20 min): its own commit
- The broken code path (`REFRESH_HANDLER=legacy`) is the broken data handling plus the naive queue behaviour, so the "before" run shows **both** halves of the incident:
  - Data: reads top-level `likes`, defaulting to `0`; always records `success`; overwrites the stored data and revision.
  - Queue:
    - 429 and 500 are retried **inside** the job with `sleep(random(1, 5))`, up to 5 times, which blocks the worker
    - Laravel's default 30s HTTP timeout
    - no per-account cap or cooldown
    - after the last retry, the final response is still recorded as a "success"
- Failing tests, run and saved to `evidence/before-tests.txt`:
  1. New-format response: likes are stored as 0 and the refresh counts as a success.
  2. HTTP 500 with an empty body: the valid profile data is wiped and counted as a success.
  3. Revision 11 is accepted, then revision 10 arrives late and overwrites it.
  4. The same job runs twice: two success rows and no duplicate detection.
  5. A missing `likes` is stored as 0 instead of being rejected.
- Commit as `repro: legacy handler + failing regression tests`.

**Done.** Details in `evidence/incident-repro.md`; raw test output in `evidence/before-tests.txt`.
- Built test-first: 15 incident tests were written before any code, and all 15 failed (`Profile` didn't exist).
- After the infrastructure and the legacy handler:
  - **8 characterization tests pass.** They pin what the broken handler does (`tests/Feature/Incident/LegacyHandlerTest.php`).
  - **6 of 7 regression tests fail**, each because of the bug (`tests/Feature/Incident/RefreshRegressionTest.php`). They resolve `RefreshHandler` from config, so step 4 only switches the default to `fixed`; the tests must not be edited.
- Full suite: 70 tests, 64 passing. The only failures are those 6.
- Added: migrations for `accounts`, `profiles` and `refresh_attempts`; models and factories (`Profile::factory()->lastValid()` is the brief's 120,000 likes at revision 10); `Enums\RefreshOutcome`; `Data\{RefreshContext, FetchResponse}`; `Contracts\{ProfileSource, RefreshHandler}`; `Sources\FakeUpstreamSource`; `Persistence\AttemptRecorder`; `Refresh\LegacyRefreshHandler`; `config/refresh.php`.
- `refresh_attempts.attempt_no` is the upstream call number within one job run. `job_attempt` is the queue's attempt number.
- Not built yet: `RefreshProfileJob`. Nothing tests it in this step; it comes with the queue work in step 5.

### 4. Protect the data (35 min): 70% of the grade
- `ProfileResponseParser` returns a `ProfileData` DTO or throws `MalformedResponse`:
  - readers are tried in the order `NestedProfileFormat`, then `TopLevelFormat`, then `OnlyFansFormat`; when both `likes` fields are present they must agree (see Assumptions)
  - a missing `likes` is invalid
  - `likes` must be a JSON integer of 0 or more; negative values, floats, strings and `null` are rejected
  - `revision` is required and must be a positive integer, or comes from `observedRevision` for the real source
  - the body must be valid JSON, under 1 MB, and decode to an object
- `ProfileWriter` makes an atomic conditional update and returns a `WriteResult`:
  ```sql
  UPDATE profiles SET ..., revision = :rev, last_success_at = now()
  WHERE id = :id AND (revision IS NULL OR revision < :rev)
  ```
  - 0 rows affected and the stored revision is equal: outcome `duplicate`
  - 0 rows affected and the stored revision is newer: outcome `stale_revision`
  - neither case changes data
  - this raw update skips Eloquent model events, so Scout isn't notified. That's fine for the database engine, but a limitation for a real search index (noted in the README).
- Profiles are created with a unique index plus `upsert` (`ON CONFLICT (username) DO NOTHING`), so concurrent jobs can't create duplicates.
- Failures only set `last_attempt_at`, `last_failure_*` and `consecutive_failures`, as the lifecycle table describes. The last valid data is never touched.
- Scheduler, `profiles:dispatch-due`, runs every minute:
  - finds due rows with `lazyById` in chunks, so memory stays flat
  - skips accounts that are paused
  - claims each profile atomically (`UPDATE ... SET refresh_pending_since = now() WHERE id = ? AND (refresh_pending_since IS NULL OR refresh_pending_since < now() - interval '1 hour')`) and dispatches only the profiles it claimed
  - `ShouldBeUnique` (uniqueId = profile id, `uniqueFor` = 1h) is a second guard
- Tests (all must pass), saved to `evidence/after-tests.txt`:
  - both response formats; both fields present and agreeing, and disagreeing
  - missing, zero, negative, float, string and `null` likes
  - tier boundary: 99,999 and exactly 100,000 give 72h; 100,001 gives 24h
  - 429, 500, timeout, malformed and 401 leave the data unchanged and never count as success
  - a duplicate run is a no-op (outcome `duplicate`)
  - an older revision arriving last is rejected (outcome `stale_revision`)
  - the unique constraint and `upsert` give a single profile. A single-process test can't prove real concurrency; the README says so.
  - the scheduler doesn't dispatch profiles that are already pending, and a stale claim is claimed again
  - a final failure clears the pending claim and schedules a backoff, not an immediate redispatch

**Done.** Built test-first: 70 new or affected tests were red (`evidence/step4-red.txt`), and the full suite is now **149 of 149 passing** (`evidence/step4-green.txt`).
- **The regression tests from step 3 pass unedited** (`git diff tests/Feature/Incident` is empty). The only change was the default `REFRESH_HANDLER` going from `legacy` to `fixed`. Incident tests: 15 of 15 passing (`evidence/after-tests.txt`).
- Added:
  - `Parsing\ProfileResponseParser` with `Formats\{NestedProfileFormat, TopLevelFormat, OnlyFansFormat}`
  - `Data\{ProfileData, WriteResult}`
  - `Enums\{FailureKind, RefreshTier}`, plus `unauthorized` in `RefreshOutcome`
  - `Exceptions\Upstream\*`
  - `Persistence\{ProfileWriter, ProfileRegistry}`
  - `Scheduling\{CompleteRefresh, DispatchDueProfiles}` and the `profiles:dispatch-due` command (every minute, `withoutOverlapping`)
  - `Jobs\RefreshProfileJob` (thin; `ShouldBeUnique` for 1h on the `refresh` queue)
  - `Refresh\RefreshProfile` (the fixed handler)
- Decisions made while building:
  - Optional fields that are missing or have the wrong type are left out, so the stored value is kept rather than cleared.
  - A payload whose `username` differs from the one requested is rejected (case-insensitive).
  - `duplicate` and `stale_revision` complete the refresh (clear the claim, schedule the next one) but don't move `last_success_at`.
  - Failure backoff is `min(2^(n-1) hours, tier)`, so 1h, 2h, 4h, ... up to 24h or 72h.
  - The fixed handler throws after recording a failure and leaves the claim in place. Final-failure handling (`CompleteRefresh::failure`) is called from the job in step 5.
- End-to-end over real HTTP (the dev database, the `upstream` container, the real job run with `dispatchSync`), with the same four scenarios against both handlers:

  | Scenario | legacy | fixed |
  |---|---|---|
  | new format | likes **0**, `success` | likes 121000, `success` |
  | old revision arrives late | overwritten to 120000/rev 10, `success` | kept 121000/rev 11, `stale_revision` |
  | 500 with an empty body | **wiped** (likes 0, rev null, name null), `success` | kept, `server_error` |
  | missing likes | likes **0**, `success` | kept, `malformed` |

### 5. Keep the queue moving (30 min)

| Failure | Classified as | Handling |
|---|---|---|
| 429 (no Retry-After) | `rate_limited` | Set an account cooldown key with a jittered TTL (`random(base, base·2^n)`, capped). Release the job for the cooldown's remaining TTL plus jitter. If a Retry-After header is ever present, it is honoured. |
| 500, 502, 503, 504, or an empty-body 5xx | `server_error` | Release with full-jitter exponential backoff: `random(0, min(cap, base·2^n))` |
| Timeout / connection error | `timeout` | Release with backoff |
| 401 / 403 | `unauthorized` | Pause the **account** (`paused_until`, `pause_reason`). Release the job until the pause ends. One alert per account, not one failure per profile. |
| 404 / other 4xx | `permanent` | `fail()` with no retry |
| Malformed body | `malformed` | `fail()` with no retry, logged at error level as a probable upstream format change |

- **Retry limit:** `tries = 0` (unlimited releases) with `retryUntil = now + 15 min`. The real limit is on **upstream attempts**: after 5 calls in this job, it calls `fail()`. Deferrals by the guards don't count, so a busy account's jobs aren't failed just for waiting.
- **Account isolation:**
  - `AccountConcurrencyLimit`: `Redis::funnel("account:{id}")->limit(max_concurrency)`, so one account can occupy at most K of the M workers. A job that doesn't get a slot is released after 1–3s with jitter.
  - `AccountGate`: while the account is paused or cooling down, its jobs release for the remaining TTL plus jitter without calling upstream. This stops the retry storm and avoids churning the queue.
- **Timeouts must nest** (set explicitly, not left at defaults):
  - HTTP `connect_timeout` 2s and `timeout` 5s
  - job `$timeout` 20s
  - Horizon supervisor `timeout` 20s and `tries` 0 (the job's own settings win)
  - `REDIS_QUEUE_RETRY_AFTER` 60s
  - so: request time < job timeout ≤ supervisor timeout < `retry_after`
  - If `retry_after` were less than the job runtime, Redis would hand the same job to a second worker while the first was still running.
  - `WithoutOverlapping("profile:{id}")->expireAfter(30)->releaseAfter(5)`: `expireAfter` is at least the job timeout (so the lock outlasts a live job) and no more than `retry_after` (so after a crash the lock has expired by the time the job reappears). The revision check makes a double run harmless even if one gets through.
- **Logging:**
  - `WithLogContext` middleware puts the `RefreshContext` fields into Laravel's `Context` facade. Laravel resets that context for every job, unlike `Log::withContext`, which would carry one job's IDs into the next job in a long-running worker.
  - A `refresh` channel writes JSON lines with `account_id`, `profile_id`, `username`, `job_uuid`, `attempt`, `handler`, `outcome`, `http_status`, `revision`, `duration_ms`, `delay` and `peak_memory_kb`.
  - Credentials and request headers are never logged. A test checks that the credential value never appears in the log output.

**Done.** Built test-first: 48 new tests were red (`evidence/step5-red.txt`), and the full suite is now **197 of 197 passing** (`evidence/step5-green.txt`).
- Added:
  - `Queue\RetryPolicy` (pure; randomness injectable) and `Data\RetryDecision`
  - `Queue\AccountThrottle`: Redis cooldown that can only be extended, account pause stored on the row, per-account deferral counter
  - Middleware `Queue\Middleware\{WithLogContext, AccountGate, AccountConcurrencyLimit}`, plus Laravel's `WithoutOverlapping`, in that order. Context comes first so deferral log lines carry the job's IDs.
  - `RefreshProfileJob`: now carries `accountId`; `tries = 0`, `timeout = 20`, `retryUntil` 15 min; `failed()` calls `CompleteRefresh::failure`
  - The `refresh` JSON log channel; `AttemptRecorder` logs every attempt
- **Upstream attempts counted per job:** the number of `refresh_attempts` rows for the job's UUID, which stays the same across releases. Deferrals never write rows, so waiting never uses up the limit.
- **Legacy mode:** the job has no middleware, and the source keeps the 30s/10s defaults, so the "before" workload in step 6 matches the original setup.
- **Timeout chain**, pinned by `TimeoutChainTest`: HTTP 5s (connect 2s) < job 20s = Horizon `refresh-supervisor` 20s < Redis `retry_after` 60s. The overlap lock expires after 30s and the funnel slot after 60s.
- **Horizon:** the `refresh-supervisor` is pinned to `minProcesses = maxProcesses = 4`. With `balance` off, Horizon still autoscales from the minimum (it started with 1 worker until this was fixed). The `default` queue has 1 worker.
- **How two workers are kept off the same long-running attempt:**
  1. `retry_after` (60s) is greater than the supervisor timeout (20s), which kills the job first, so Redis never hands out a job that's still running.
  2. `WithoutOverlapping("profile:{id}")` stops a second job for the same profile from running alongside it. It expires after 30s, so a crashed worker's lock has gone by the time Redis re-delivers its job (60s).
  3. If both of those were bypassed, the conditional revision write still makes a second run a harmless `duplicate`.
- **Smoke test under real Horizon** (4 workers, real `upstream` container):
  - account B's profile succeeded immediately while account A was getting 429s
  - account A was released with randomized, growing account cooldowns (7s, 16s, 29s) and succeeded on attempt 4
  - all four of A's log lines share one job UUID

### 6. Workload, crash replay and report (25 min)
- `workload:run --mode=legacy|fixed`:
  - **Account A (busy):** 30 profile jobs. The upstream returns 429 for the first 10 seconds, then serves valid new-format responses (likes 121000, revision 11).
  - **Account B (healthy):** 15 profile jobs, always valid.
  - 4 Horizon workers. The counts and timings are written to the README.
  - It resets the data, accounts and scenarios before each run, so both modes start from the same state.
- `queue:sample`, run during the workload, records once a second:
  - waiting jobs: the length of `queues:refresh`, plus jobs in `queues:refresh:delayed` that are already due
  - the oldest waiting job's age, from the job at the head of the list. Age is measured from **first dispatch**, using Horizon's `pushedAt` in the payload. I believe a released job keeps its original `pushedAt`; this is checked in this step and the README states the result.
  - deferral counters for each account
- `workload:report` reads `refresh_attempts`, `profiles` and the samples. For each account it shows:
  - claimed successes, verified successes, upstream attempts, attempts per verified success, deferrals
  - the highest and final oldest-wait age, and peak memory for each attempt
  - stored-data checks: likes = 121000 and revision = 11, no zeroed rows, no duplicate profiles, and for account B the time of its first verified success compared with account A's
- Crash replay:
  - Deterministic test: run the job, then run the same payload again after its DB write. The second run is recorded as `duplicate` and the data doesn't change.
  - Manual run (optional; cut first if time is short): with `CRASH_AFTER_WRITE=1` the worker sleeps after its write, then `docker compose exec horizon kill -9 <worker pid>`. After `retry_after` (60s) the job is reserved again; the overlap lock has expired by then (30s), and the result must be `duplicate`.
  - What this doesn't prove: a crash in the middle of the DB transaction, the network splitting between the app and Redis, Redis failover or losing data, or a real OOM kill under memory pressure. The README says so.
- Save the results to `evidence/before-workload.txt` and `evidence/after-workload.txt`.

**Done.** Built test-first: 19 new tests were red (`evidence/step6-red.txt`), plus 5 more added during the step when the real runs exposed problems. The full suite is now **224 of 224 passing** (`evidence/step6-green.txt`).
- Added:
  - `workload:run` and `workload:report`
  - `Workload\{PrepareWorkload, QueueSampler, WorkloadReporter}`
  - the DTOs `WorkloadSettings`, `QueueSnapshot`, `WorkloadReport` and `AccountWorkloadReport`
  - the tables `workload_runs` and `queue_samples`
- The plan's separate `queue:sample` command became the sampling loop inside `workload:run`.
- **Switching modes:** `REFRESH_HANDLER` is passed through `compose.yaml` to `laravel.test` and `horizon`; `REFRESH_HANDLER=legacy ./vendor/bin/sail up -d` reproduces the incident. `workload:run` refuses to start if its mode doesn't match the handler (`config('refresh.handler')`). phpunit pins `fixed`.
- **Results, before → after** (30 busy profiles with a 10s 429 window, 15 healthy profiles, 4 workers):

  | | legacy | fixed |
  |---|---|---|
  | verified successes (121000 likes, rev 11) | 0 / 45 | 45 / 45 |
  | successes claimed by the handler | 45 | 45 |
  | profiles zeroed | 45 | 0 |
  | attempts per verified success, busy account | n/a (none) | 1.13 |
  | healthy account: oldest waiting job | 10.1s | 1.0s |
  | healthy account: all verified by | never | 1s |
  | busy account: all verified by | never | 14s (429 window is 10s) |
- **Oldest waiting job is reported per account.** The queue-wide number went *up* under the fix (10s → 13s), because jobs that the busy account deliberately holds during its cooldown keep their first-dispatch age. Only the per-account number shows the isolation. The sampler reads the account ID from the serialized command without unserializing it.
- **`pushedAt` survives releases (checked):** busy-account jobs were released up to 29 times and still report ages up to 13s. If release reset `pushedAt`, no age could exceed the 1–3s release delay.
- **Two problems the real runs found, each fixed test-first:**
  1. *The concurrency funnel throttled the healthy account by itself.* A job that found both slots busy was released for 1–3s, while a fetch takes about 30ms, so 15 healthy jobs took 10s. Now it polls for a slot every 100ms for up to `refresh.concurrency.wait_seconds` (2, which is 1–2s in practice because Laravel's limiter counts whole seconds) before releasing. The healthy account then finished in about 1s. *(Superseded after the second review: the wait blocked workers, so a job that finds no slot is now released at once, and workers poll every 0.5s.)*
  2. *A crash between the profile write and the attempt row lost the record of the write.* The first manual `kill -9` replay showed only a `duplicate` row and no `success`. The write and its attempt row now commit in one transaction, and the crash hook runs after that commit.
- **Crash replay under real Horizon** (`evidence/crash-replay.txt`):
  - `REFRESH_PAUSE_AFTER_WRITE_SECONDS=15` holds the job after its commit, then `pkill -9` kills every worker.
  - About 60s later Redis delivered the same UUID as attempt 2, which was recorded as `duplicate`. The data was unchanged, `last_success_at` was kept and the pending claim was cleared.
  - The deterministic version is `CrashReplayTest`.

### 7. Real source, Scout and docs (25 min)
- `OnlyFansProfileSource`, the outcome of the step 2 spike:
  - same interface as the fake upstream
  - streamed response with a 1 MB body cap; only the needed fields are decoded
  - signing headers and cookie come from `.env`
  - the README states plainly whether a live fetch worked
- `Profile` uses `Searchable` with the Scout database engine, searching `username`, `name` and `about`. Set `SCOUT_QUEUE=false`: the database engine's `update()` only handles embeddings, so queued sync jobs would do nothing.
- Memory: lazy cursors, no raw bodies stored, Horizon `memory` limit and `maxJobs`, peak memory logged for every attempt and reported.
- `README.md`: the failure, evidence, fix, before/after table (claimed and verified), remaining limits, assumptions, time spent, production plan (first 15 minutes, rollout, rollback triggers, verifying recovery), and the 50M/day scaling section.
- `AI.md`: tools used, what was checked, incorrect suggestions caught, what wasn't verified.
- Package `Firstname_Lastname.zip` with source, lockfiles, fixtures, tests and evidence, excluding `vendor/` and `.env`.

**Done.** Built test-first: 27 new tests. `evidence/step7-red.txt` has the first 19 (source, command, search), 18 of them failing. The 8 recovery and legacy tests came later in the step and also started red, except one characterization test that passes by design (the fixed handler alone cannot heal a zeroed profile). The full suite is now **251 of 251 passing** (`evidence/step7-green.txt`).
- **`OnlyFansSource`** (`REFRESH_SOURCE=onlyfans`):
  - sends a signed guest request with `x-bc` and an optional cookie
  - streams the body, reading at most 1 MB + 1 byte
  - uses the fetch time in ms as the observed revision
  - reports the "Something went wrong" 400 as 401, so the account is paused
  - passes only allow-listed headers on
- **One live fetch through PHP worked** (`onlyfans:fetch`, `evidence/live-fetch-php.txt`): HTTP 200 and a valid profile, with no cookie and no `/init` call.
- **Scout:** `Profile` is `Searchable` (database engine, `ILIKE`), with `SCOUT_QUEUE=false`. `GET /api/profiles?q=` searches, and `GET /api/profiles/{username}` returns a profile with its refresh state.
- **Recovery (not in the original plan):** the fixed handler can't heal profiles the legacy handler zeroed. They're stored at revision 11, so re-fetching revision 11 is a `duplicate`.
  - `profiles:repair --since --apply` restores the last valid likes and revision from `refresh_attempts`, or clears the revision when there's no history, and makes the profile due.
  - Verified under Horizon (`evidence/recovery.txt`): without repair there were 45 duplicates and the zeros stayed; with repair, 45 of 45 were verified.
- **Legacy reproduction fixed:** the legacy handler now closes its claim and schedules the next refresh like any success. That's what the brief's "marks every response successful" means here. It also shows that a zeroed profile drops to the 72h tier.
- **Docs and packaging:** `README.md` and `AI.md`, plus `scripts/package.sh Firstname_Lastname`, which runs `git archive` of HEAD, so `vendor/`, `.env` and the rules file can't be included.
- **Follow-up to an outside review of commit 76a786f** (test-first, 8 more tests, suite **259 of 259 passing**):
  - The workload now runs on its own `refresh-workload` queue, dispatches only its own accounts' profiles, clears only its own queue, and refuses to run in production. Before this, it deleted the shared `refresh` queue.
  - `profiles:track <username> --now` starts tracking profiles. `REFRESH_SOURCE` is passed through compose.
  - A live profile was refreshed end to end by a Horizon job from the real API, then stored and served (`evidence/live-refresh.txt`). Both workloads were re-run on the isolated queue.
- **Follow-up to a second outside review of commit 1df6531** (test-first, suite **281 of 281 passing**, `evidence/review2-green.txt`). Nine fixes:
  - repair acts only on evidence, and clears abandoned claims
  - a body that fails mid-stream is a retryable timeout
  - a job finds no slot → released at once; workers' idle sleep cut to 0.5s; fairness measured before and after
  - atomic Lua cooldown
  - account protection survives the retry cap
  - workload reports are stored
  - the `reason()` call is fixed
  - the nested username is checked

  It also adds full field coverage (`upstream_id`, plus an allow-listed `extra`), and the README now covers live setup and states the live limits.
- **Follow-up to a third review of commit 27a75b7** (test-first, suite **289 of 289 passing**):
  - Repair restores the latest demonstrably valid state, including a validated 0.
  - The extras are merged key by key instead of replaced.

## Cut-list if time runs short
Steps 4 and 6 (before/after workload) are 85% of the grade and are never cut. Cut in this order:
1. Scout beyond a one-line `Searchable` on `Profile`
2. The manual `kill -9` demo (the deterministic replay test covers most of it)
3. Profile fields beyond `likes`, `revision`, `name` and `username`
4. Account pause on 401/403 (fall back to `permanent`)

## Scaling section (README) outline
- Measure: peak arrivals compared with the 579/s average, the job duration distribution (p50/p99), concurrency (≈ arrival rate × duration), retry amplification (attempts per verified success, especially during 429 storms), deferral rate, DB write QPS and lock waits, Redis memory and ops/s, upstream limits per account and IP, and the size distribution of the largest accounts.
- Likely first bottleneck: one DB write per attempt (the profile update plus the attempt row), plus retry and deferral amplification. After that, single-node Redis: one hot queue list, the delayed sorted set, and funnel keys.
- First change: defer whole accounts in the scheduler instead of releasing each job, so jobs for a cooling account are never dispatched. Batch attempt-log inserts. Shard queues by account hash across Redis instances or a cluster.

## Open decisions
- [x] Containerised with Sail: PHP 8.5, Postgres 18, Redis 8
- [ ] Credentials or signing for the live OnlyFans fetch, if available (step 2 spike decides how far this goes)

## Time log
| Step | Planned | Actual |
|---|---|---|
| 0 Setup | 10m | ~45m (Docker, Sail, port conflicts) |
| 1 Fake upstream | 15m | ~25m (TDD, upstream container) |
| 2 Live-fetch spike | 20m | ~25m (spike + TDD signer) |
| 3 Repro | 20m | ~30m (TDD, schema, legacy handler) |
| 4 Data protection | 35m | ~45m (TDD, 79 new tests) |
| 5 Queue | 30m | ~45m (TDD, 48 new tests, Horizon fix) |
| 6 Workload/report | 25m | ~60m (TDD, 2 real-run findings fixed) |
| 7 Real source/docs | 25m | ~90m (TDD, recovery, docs) |
