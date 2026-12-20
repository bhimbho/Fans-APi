# Fans API: profile refresh incident, fix and recovery

A small Laravel 13 service that fetches OnlyFans profiles. It runs on Postgres, Redis, Horizon and Scout, all in Laravel Sail containers. I used it to reproduce the upstream incident, fix it, repair the damage it caused, and measure the result.

**The short version**
- **Cause:** upstream moved `likes` under `profile` at revision 11. The handler read only the top-level field, defaulted it to 0, and recorded every response, including 429s and empty 500s, as a success.
- **Damage:** in the workload, 45 of 45 profiles were zeroed and all 45 were reported as successful. Because likes 0 falls in the slow 72h tier, the damage would also have stayed hidden for 3 days.
- **Fix:**
  - The parser validates responses at the boundary.
  - A write only lands if its revision is newer than the stored one.
  - Failures are recorded as failures.
  - Retries happen through the queue, with per-account cooldowns, concurrency caps and pauses.
- **Live retrieval:** with `REFRESH_SOURCE=onlyfans`, the service tracks a real OnlyFans profile, and a Horizon job fetches it, validates it and stores it: every covered field, including the upstream id. That was verified end to end, twice (`evidence/live-refresh.txt`).
- **Recovery:** the fix alone cannot heal the damage. The zeroed rows are stored at revision 11, so re-fetching revision 11 counts as a duplicate. `profiles:repair` never guesses values: an explicit 0 is valid, so a zero from an HTTP 200 is only re-checked against the upstream. The next fetch restored all 45 to 121,000 likes at revision 11. This was verified under real Horizon.
- **Tests:** 289 (999 assertions), built test-first one step at a time. The red and green output of every step is in `evidence/`.

## Setup

**Prerequisites:** Docker (Desktop or Engine with Compose v2) and git. Nothing else on the host: PHP 8.5, Postgres 18, Redis 8, Horizon and the fake upstream all run in containers.

**Host ports used:** 80 (app, Horizon and the fake upstream), 55432 (Postgres) and 6380 (Redis). If one is taken, change `APP_PORT`, `FORWARD_DB_PORT` or `FORWARD_REDIS_PORT` in `.env`.

```sh
git clone https://github.com/bhimbho/Fans-APi.git fansapi && cd fansapi   # or unzip the submission
cp .env.example .env

# Install dependencies once with Sail's composer image. There is no 8.5 image, so platform
# checks are skipped; the app itself runs on PHP 8.5 in the containers.
docker run --rm -u "$(id -u):$(id -g)" -v "$(pwd)":/var/www/html -w /var/www/html \
    laravelsail/php84-composer:latest composer install --ignore-platform-reqs

./vendor/bin/sail up -d            # app, fake upstream, horizon, scheduler, pgsql, redis (first build takes a few minutes)
./vendor/bin/sail artisan key:generate
./vendor/bin/sail artisan migrate
```

**Check it works:**

```sh
./vendor/bin/sail test                          # 289 tests (Postgres `testing` DB, Redis DB 15); about 10s
./vendor/bin/sail artisan workload:run --mode=fixed   # about 20s: both accounts verified, 0 zeroed, 0 duplicates
curl 'localhost/api/profiles?q=workload'        # the workload's profiles, through Scout
```

Horizon's dashboard is at `http://localhost/horizon`.

**Reproducing the incident and the recovery** (sections 1 and 4):

```sh
REFRESH_HANDLER=legacy ./vendor/bin/sail up -d          # workers run the broken handler
./vendor/bin/sail artisan workload:run --mode=legacy    # 45 of 45 profiles zeroed, all reported as success
./vendor/bin/sail up -d                                 # back to the fixed handler
./vendor/bin/sail artisan profiles:repair --since="-1 hour"           # dry run: what would change
./vendor/bin/sail artisan profiles:repair --since="-1 hour" --apply   # the scheduler re-fetches them within a minute: 45 at 121000 likes
```

**Live OnlyFans source (optional):** needs a signing-rules file that is not in the repo; see "Live setup" in section 8.

**After changing `.env`, restart every container:** `./vendor/bin/sail down && ./vendor/bin/sail up -d`. `sail up -d` only recreates containers whose compose settings changed. The scheduler (`schedule:work`) is a long-running process: it keeps the environment it started with and passes it to every command it runs. While testing these instructions I found the scheduler still using a default app name from before a rename. So it queued refreshes under a different Redis prefix from the one Horizon reads, and they sat there unprocessed.

**Stopping:** `./vendor/bin/sail down` (add `-v` to delete the database and Redis volumes).

### Commands

| Command | What it does |
|---|---|
| `REFRESH_SOURCE=onlyfans ./vendor/bin/sail up -d` | Workers fetch from the real OnlyFans API instead of the fake upstream. Needs the signing rules file; see "Live setup" in section 8. |
| `sail artisan profiles:track <username>... [--account=] [--now]` | Start tracking profiles. `--now` queues their first refresh immediately; otherwise the scheduler picks them up. |
| `REFRESH_HANDLER=legacy ./vendor/bin/sail up -d` | Run the workers with the broken handler. Run `sail up -d` without the variable to go back to the fix. |
| `sail artisan workload:run --mode=legacy\|fixed [--rate-limit-seconds=10] [--busy-delay-ms=0]` | Seed the two-account workload, dispatch it on its own queue, sample the queue every second and print and store the report. The mode must match the workers' handler. Not allowed in production. `--rate-limit-seconds=0 --busy-delay-ms=3000` is the slow-backlog fairness case. |
| `sail artisan workload:report [run]` | Print a run's stored report (or the latest run's report, built live). |
| `sail artisan profiles:dispatch-due` | Claim due profiles and queue one job each. The scheduler runs this every minute. |
| `sail artisan profiles:repair --since=<time> [--apply]` | Find profiles the legacy handler zeroed, repair what there is evidence for, and make them due. A dry run unless `--apply` is given. |
| `sail artisan onlyfans:fetch <username>` | Fetch one profile from the real API and validate it. Stores nothing and prints no values. |
| `GET /api/profiles?q=ivy`, `GET /api/profiles/{username}` | Scout search, and one profile with its refresh state. |

The fake upstream is at `http://localhost/fake-upstream/users/{username}` (`/fake-upstream/users/{username}` inside the Docker network). Its responses are scripted per username: status, fixture, delay, a count or time window, and Retry-After.

## Results

The same repeatable workload ran against both handlers under Horizon with 4 workers:
- **busy account:** 30 profiles; the upstream sends 429 with no Retry-After for 10s, then valid data
- **healthy account:** 15 profiles, always valid

| | before (legacy) | after (fixed) |
|---|---|---|
| Successes the handler claimed | 45 | 45 |
| **Successes verified in the database** (121,000 likes, revision 11) | **0** | **45** |
| Profiles zeroed | 45 | 0 |
| Upstream attempts per verified success, busy account | ∞ (44 attempts, 0 verified) | 1.13 (34 / 30) |
| Upstream attempts per verified success, healthy account | ∞ (15 / 0) | 1.00 |
| Healthy account: oldest waiting job (sampled every 1s) | 12.1s | **never seen waiting** |
| Healthy account: all profiles verified | never | after 4s |
| Busy account: all profiles verified | never | after 28s (18–42s across 6 runs; see below) |
| Duplicate profiles | 0 | 0 |

Source files: `evidence/before-workload.txt` and `evidence/after-workload.txt`. Run them again with `workload:run` (see Setup).

**Why the busy account's finish time varies:** its account cooldown is randomized (5–10s first, then growing). When a probe lands just before the scenario's 10s 429 window ends, it gets another 429, and that job's next cooldown doubles. I checked this in the logs of the slowest runs. Retry cost doesn't vary: 1.07–1.13 attempts per verified success in every run.

**Fairness with slow requests** (`evidence/fairness-before.txt`, `fairness-after.txt`). The reviewer's case: every busy-account response takes 3s (no 429s), with 30 busy jobs queued ahead of 15 healthy ones.

| | worker waits up to 2s for the account's slot (before) | job released at once (after) |
|---|---|---|
| Healthy account: first and last verified success | 20s / 20s | **0s / 0s** |
| Healthy account: oldest waiting job | 19.2s | **never seen waiting** |
| Busy account: all verified | 48s | 52s (its own cap: 2 slots × 3s × 30 profiles = 45s) |
| Busy-account deferrals (no upstream call) | 38 | 710 |

Blocking for a slot made the spare workers wait on the busy account, so healthy work queued behind its backlog. Releasing at once fixes that. The cost is churn: about 14 cheap deferrals a second for the busy account, each a Redis funnel check with no upstream call. Account-aware dispatch would remove that churn (scaling section).

**The workload doesn't touch real work:**
- It runs on its own `refresh-workload` queue, which Horizon serves after `refresh`.
- It dispatches only its own two accounts' profiles.
- Before a run it clears only its own queue.
- It refuses to run in production.

**Claimed and verified successes are counted separately.** A completed queue job, or a `success` row, doesn't prove a profile was refreshed. "Verified" means the stored row holds the expected values. Under the legacy handler the two numbers are 45 and 0.

**The oldest waiting job is reported per account.** The queue-wide figure rose under the fix, from 12s to 23s. That's because the busy account's jobs are held deliberately during its cooldown, and they keep their first-dispatch time. Only the per-account figure shows what matters: the healthy account no longer waits behind the busy one. Ages are measured from Horizon's `pushedAt`. I checked that `pushedAt` survives a release: jobs released many times still reported ages of 23s.

**Each run's report is stored when the run finishes.** The next run deletes and recreates the workload accounts, so `workload:report <old run>` prints the stored report. It refuses, rather than mixing in another run's data, for an old run that never finished.

## 1. Investigation: reproducing the incident

`LegacyRefreshHandler` (`REFRESH_HANDLER=legacy`) is the broken integration as described in the brief, kept so it can be measured. `tests/Feature/Incident/LegacyHandlerTest.php` pins its behaviour: those tests pass against the broken code. `RefreshRegressionTest` states the correct behaviour: 6 of its 7 tests fail on the legacy handler (`evidence/before-tests.txt`) and all pass on the fix (`evidence/after-tests.txt`).

| Upstream sends | Legacy stored | Recorded as |
|---|---|---|
| `profile.likes = 121000`, revision 11 | **likes 0**, revision 11 | success |
| 500 with an empty body | **likes 0, revision and name null** (profile wiped) | success, after 6 calls and 5 sleeps on the worker |
| 429 on every call | **likes 0** | success, after 5 sleeps |
| Revision 10 arriving after revision 11 | revision 10 (**newer data overwritten**) | success |
| The same response twice | unchanged | two successes |
| `likes` missing | **likes 0** | success |

Two more problems turned up while reproducing it:
- **A zeroed profile drops into the 72h tier** (likes ≤ 100,000), so a "successful" zeroing isn't looked at again for 3 days.
- **429s are retried by sleeping on the worker.** Under load, one rate-limited account holds every worker, and the other accounts wait behind it: head-of-line blocking. This shows in the "oldest waiting job" row of the results table.

Full write-up: `evidence/incident-repro.md`.

## 2. Protecting the data

A refresh runs: fetch → classify the status → parse and validate → conditional write plus attempt row (in one transaction) → schedule the next refresh. See `app/Refresh/RefreshProfile.php`.

- **Validation at the boundary** (`ProfileResponseParser`). Raw JSON never gets past it; everything after it uses the `ProfileData` DTO. The parser rejects as `malformed`:
  - an empty or invalid JSON body, a body that isn't an object, a `profile` that isn't an object, or a body over 1 MB
  - a username mismatch, wherever the payload names the user (at the top level and in the nested `profile`)
  - a missing, negative, non-numeric, float or null `likes`. **Explicit `0` is valid.** Numeric strings like `"121000"` are rejected on purpose, and a test pins that.
  - top-level `likes` and `profile.likes` disagreeing (when they agree, the value is accepted)
  - formats are read by small strategy classes: nested (new), top-level (old), and OnlyFans (`favoritedCount`)
- **Failures never count as success, and never touch the data.** The fetch status is classified first:
  - 429 → `rate_limited`
  - 401 or 403 → `unauthorized`
  - 500 or above → `server_error`
  - any other non-2xx → `permanent`
  - a connection error, or the body failing while it streams → `timeout`

  A failure records an attempt row and updates `last_attempt_at` and `last_failure_at`/`reason`. The profile data and `last_success_at` are left alone.
- **No overwrite by older data.** The write is `UPDATE … WHERE revision IS NULL OR revision < :rev`:
  - an older revision is recorded as `stale_revision`
  - the same revision is a `duplicate`
  - the database decides, so timing and concurrency can't break it
- **No duplicate profiles:** a unique index on `username`, with usernames stored lower-case and inserted with `insertOrIgnore`.
- **Distinguishable state on each profile:** `last_attempt_at`, `last_success_at`, `last_failure_at`, `last_failure_reason` and `consecutive_failures`, plus a `refresh_attempts` row for every upstream call (outcome, HTTP status, revision, likes, duration, peak memory).
- **Refresh tiers:** 24h for likes over 100,000, otherwise 72h (exactly 100,000 is 72h). After a final failure the backoff is `min(2^(n-1) h, tier)`.
- **Pending work is not rescheduled.** The dispatcher claims a profile atomically (`refresh_pending_since`) before queuing it. It skips claimed profiles and paused accounts. A claim older than 60 minutes is treated as abandoned.

## 3. Keeping the queue moving

**Retries happen on the queue, not on the worker.** `RefreshProfileJob` catches typed upstream exceptions, and `RetryPolicy` decides what happens next:

| Failure | Decision |
|---|---|
| 429 | Cool down the **whole account**. Use Retry-After when it's sent; otherwise a random value in `[5·2^(n-1), 5·2^n]` seconds, capped at 60. The job is released after the cooldown plus 0–2s. Extending a cooldown is one atomic Redis script, so two workers can't shorten each other's cooldown. |
| 500+ / timeout | Release with full jitter: `random(0, min(60, 2·2^n))`, at least 1s. |
| 401 / 403 | Pause the account for 10 minutes; the job comes back after the pause plus 0–30s. |
| Malformed / permanent | Fail now. Retrying won't change the answer. |

Limits:
- A job gives up after 5 upstream attempts, counted as `refresh_attempts` rows for the job's UUID.
- A job also gives up 15 minutes after its first dispatch (`retryUntil`).
- `tries = 0`: deferrals don't use up attempts.
- **Account protection doesn't depend on the job's retry budget.** A 429 or 401 on a job's last attempt still cools down or pauses the account, because the account's other profiles would hit the same limit.

When a job finally fails, `failed()` records the failure and schedules the backoff.

**Account isolation.** The job middleware runs in this order:
1. `WithLogContext`
2. `WithoutOverlapping("profile:{id}")`
3. `AccountGate`: a job for a cooling or paused account is released without calling upstream. It's counted as a *deferral*, not an attempt.
4. `AccountConcurrencyLimit`: a Redis funnel capping each account at `max_concurrency` workers. A job that finds no free slot is **released at once** (for 1s, which the Redis queue rounds to 0–1s). It never holds a worker.

One busy account can therefore use at most its own slots, a worker is never tied up waiting for that account, and its cooled-down jobs cost no upstream calls.

This went through three versions, each measured:
1. **A 1–3s release.** The healthy account throttled itself: fetches take about 30ms, so 15 jobs took 10s.
2. **Waiting up to 2s for a slot.** Fast in the 429 workload, but the reviewer was right that it breaks fairness. With slow requests, the spare workers waited on the busy account (healthy: 20s, see the fairness table).
3. **Now: release at once for 1s, with the refresh workers' idle sleep at 0.5s** (it was 3s). Without the shorter sleep, deferred jobs sat in the queue while every worker slept, and the healthy account took 15–18s.

**Timeouts and `retry_after`:**

```
HTTP connect 2s, total 5s  <  job timeout 20s (= Horizon refresh-supervisor timeout)  <  Redis retry_after 60s
WithoutOverlapping lock expires after 30s; account funnel slot expires after 60s
```

- `retry_after` must be longer than the longest a job can run. Otherwise Redis hands a job that's still running to a second worker. The 20s timeout kills a stuck job long before 60s.
- Overlap locks and funnel slots expire on their own, so a worker killed with `kill -9` can't block its profile or account forever.
- If all of that failed anyway, the conditional write would still make the second run a harmless `duplicate`.
- `TimeoutChainTest` pins these relationships.
- The legacy handler keeps the HTTP client's defaults (30s and 10s) and retries inside the job: up to 6 calls of 30s plus up to 25s of sleeping. That can outlast `retry_after`, and then the job runs twice at once.

**Crash after the database write** (`evidence/crash-replay.txt`):
1. With `REFRESH_PAUSE_AFTER_WRITE_SECONDS=15`, a worker commits its write, then pauses before acknowledging the job.
2. I killed every Horizon worker with `kill -9` during that pause.
3. About 60s later Redis delivered the same job UUID again, as attempt 2. It was recorded as `duplicate`: the data was unchanged, `last_success_at` was kept, and the claim was cleared.

The first time I ran this, the `success` row for the original write was missing. The crash had landed between the profile write and the attempt row. The two now commit in one transaction. `CrashReplayTest` covers this deterministically.

## 4. Recovery: repairing the damage

The fix stops new damage, but it can't undo the existing damage:
- Legacy stored likes 0 *at revision 11*. Re-fetching revision 11 is a `duplicate`, so the zero would stay until upstream publishes revision 12.
- Legacy also scheduled those profiles 72h out.

`profiles:repair --since=<incident start>` (`app/Recovery/RepairCorruptedProfiles.php`) handles this. **It only changes data where there is evidence of corruption.** An explicit 0 is valid likes, so a legacy "success" with likes 0 is not proof of damage on its own.

**Candidates:** stored likes are 0 or null, and a legacy `success` that stored likes 0 within the window is still what's stored (same revision). Zeros the fixed handler validated are never candidates, and nor are profiles that changed since.

**What it does with each candidate:**

| Evidence on the legacy attempt | Meaning | Repair |
|---|---|---|
| Error status (a 429 or 500 recorded as success) | Certain damage: the response had no data | Restore the **latest demonstrably valid** likes and revision from `refresh_attempts`, which may be 0; with no history, clear the revision |
| HTTP 200 with likes 0 | Ambiguous: the new-format bug, or a real 0 | **Leave the data alone.** Lower the revision watermark by one, so the fixed handler can fetch the same revision once more and validate it. Older revisions are still refused. |

"Demonstrably valid" means one of two things:
- an attempt the fixed handler validated, with any likes, including 0
- a legacy 2xx success with likes above 0

A legacy zero is never used as evidence, because the bug produced exactly that. Example: 120000 at rev 10, then a validated 0 at rev 11, then a legacy 500 wipe. This is restored to 0 at rev 11, not 120000.

In both cases:
- The profile becomes due now.
- A pending claim with no job behind it is cleared. A queued or running job holds the profile's unique-job lock, so "no lock" means abandoned. A claim that a live job holds is left alone; that job will re-fetch and clear it.
- Every update is conditional on the damaged state, so a refresh that lands in between is never overwritten.
- Each change is logged as `refresh.repair`, with its evidence.

Without `--apply` it's a dry run.

Verified end to end under Horizon (`evidence/recovery.txt`):

| Step | zeroed | verified (121000 / rev 11) | outcomes |
|---|---|---|---|
| Legacy incident | 45 | 0 | 45 "success", next refresh in 72h |
| Fix deployed, everything re-fetched, **no repair** | 45 | 0 | 45 `duplicate` |
| `profiles:repair --apply`, then re-fetch | **0** | **45** | 45 `success`, back on the 24h tier |

In this run all 45 damaging attempts were HTTP 200s, so all went through the "re-check against upstream" path. The tests cover the other paths: restore from history, reset with no history, a legitimate legacy zero that stays 0, and abandoned versus live claims (`RepairCorruptedProfilesTest`).

## 5. Observability

- **`storage/logs/refresh.log`** holds JSON lines: `refresh.attempt` (every upstream call), `refresh.deferred` (with the reason: `account_paused`, `account_cooldown` or `account_concurrency`), `refresh.retry` (the decision and delay), `refresh.failed` and `refresh.repair`. Every line carries `account_id`, `profile_id`, `username`, `job_uuid`, `attempt` and `handler` through Laravel `Context`, so one job can be followed across releases. Credentials and request headers are never logged, and a test checks that.
- **`refresh_attempts`** is the source of truth for success rates, attempts per verified success and outcome mix.
- **Redis** holds deferral counters per account.
- **`queue_samples`** stores the queue depth and oldest waiting age (overall and per account) for each workload run.
- **Peak memory** is recorded on every attempt and reported per account. It was about 41 MB per worker in both runs. Horizon recycles workers at 128 MB or after 1,000 jobs.

## 6. Production plan

**First 15 minutes of the incident**
1. **Stop the damage.** `php artisan horizon:pause-supervisor refresh-supervisor` (or pause the scheduler). Every refresh was destroying data, so no refresh is better than this one.
2. **Measure the blast radius:**
   ```sql
   select count(*) from profiles where likes = 0 and last_success_at >= :incident_start;
   select outcome, count(*) from refresh_attempts where created_at >= :incident_start group by 1;
   ```
3. **Find the start time:** the first `success` row with `likes = 0` where the profile previously had likes above 0. That's `--since` for the repair.
4. **Keep the evidence:** snapshot `profiles` (or rely on point-in-time recovery) before changing anything.

**Rollout**
1. Run the workload and the regression suite in staging.
2. Deploy the fixed handler with the scheduler still paused, then resume Horizon. Restart **every** long-running process on deploy: `horizon:terminate` for the workers, and a restart of the `schedule:work` process. A scheduler left running keeps its old environment and code, and here that once meant queueing under the wrong Redis prefix (see Setup).
3. `profiles:repair --since=… ` as a dry run; check the count against the blast-radius query; then `--apply`.
4. Resume the scheduler. Damaged profiles are due now, so they are re-fetched first.

**Rollback triggers.** Watch the first 30 minutes:
- verified/claimed success below 99%
- the `malformed` share above 1% (a third format, or a parser bug)
- attempts per verified success above 2
- any account's oldest waiting job above 5 minutes
- a sustained rise in failed jobs
- any new `likes = 0` written over a non-zero value

Rollback means pausing refresh and investigating. **Never switch back to the legacy handler:** it destroys data.

**Verifying recovery**
- The damaged-profile count goes to 0.
- `refresh_attempts` since the deploy shows `success`, `duplicate` and `stale_revision` instead of zeros.
- The stale-profile backlog (`next_refresh_at < now() - interval '1 hour'`) drains.
- Spot-check a sample against the upstream (`onlyfans:fetch`).

## 7. Scaling to 50M jobs/day

50M/day averages **579 jobs/s**. I'd plan for at least 3× that at peak (≈1,750/s).

**What to measure first**
- **Real job duration.** The live fetch took 769ms, the fake upstream about 30ms. Concurrency ≈ arrival rate × duration, so 1,750/s × 0.8s ≈ 1,400 jobs in flight, mostly waiting on network.
- **Retry amplification:** attempts per verified success, worst during 429 storms.
- **Deferral rate:** jobs released without doing any work.
- **Upstream limits** per account and per IP.
- **Database write load:** each refresh is about 3 writes (conditional update, attempt insert, scheduling update), so ≈1,750 writes/s average and 5,000+ at peak. Also row-lock waits on hot profiles.
- **Redis load:** about 10 operations per job (push, reserve, ack, funnel, locks, cooldown check). That's ≈6k ops/s average, which is fine for one node. The hot spots are the single `queues:refresh` list and the delayed sorted set.
- **Account size distribution:** a few huge accounts dominate the cooldowns.

**Likely first bottleneck:** wasted work, not raw throughput. A cooling or saturated account with 10,000 queued jobs costs a pop, a check and a release for every one of them, again and again. The fairness run shows this already: 710 deferrals for 30 profiles. After that come Postgres write IOPS and the attempt-log table's growth (about 50M rows a day).

**What I'd change first**
1. **Account-aware dispatch.** The scheduler shouldn't dispatch jobs for an account that's cooling, paused or at its cap, and should dispatch in batches sized to each account's budget. That removes most deferrals.
2. **Partition `refresh_attempts` by day**, keep a short retention window, and batch inserts. Move long-term metrics to a time-series store.
3. **Shard queues by account hash** across Redis nodes or a cluster, with Horizon supervisors per shard. Funnel and cooldown keys move with the account.
4. **Async HTTP inside a job** (fetch N profiles of one account at once, within its concurrency budget) instead of one worker process per in-flight request, because the work is mostly network wait.
5. **Read replicas** for search and the API, so they don't compete with refresh writes.

## 8. Real OnlyFans source and Scout

- **`OnlyFansSource`** (`REFRESH_SOURCE=onlyfans`) implements the same `ProfileSource` contract as the fake upstream:
  - It sends a signed guest request (`DynamicRulesSigner`; rules from a JSON file outside the repo) with an `x-bc` fingerprint and an optional session cookie.
  - It streams the body and never reads past 1 MB. A body that fails mid-read is a transport failure (`timeout`, retried, attempt recorded), and the stream is always closed.
  - The API has no revision, so it uses the fetch time in ms instead. This is a weaker guarantee than an upstream revision (see the next bullet).
  - The API answers a rejected signature with `400 "Something went wrong"`. The adapter reports that as 401, so the account is paused instead of the profile being failed.
  - Only `content-type` and `retry-after` headers leave the adapter.
- **Ordering guarantee on the live source.** With fake-upstream revisions, the conditional write proves that older *data* never overwrites newer data. With fetch time standing in for the revision, it only proves that an *earlier fetch* never overwrites a later one. It says nothing about how fresh the upstream's data was, and it relies on the workers' clocks agreeing (NTP). A slow request that started first and finished last is correctly dropped. Two fetches whose clocks disagree could still be ordered wrongly.

**Field coverage**, the same for both sources. Everything else in the roughly 80-key payload is deliberately not stored, and the raw body never is.

| Upstream field | Stored as | API field |
|---|---|---|
| `username` | `username` (lower-case, unique) | `username` |
| `id` | `upstream_id` | `upstream_id` |
| `favoritedCount` / `profile.likes` / `likes` | `likes` | `likes` |
| `name`, `about` | `name`, `about` | same |
| `avatar`, `header` | `avatar_url`, `header_url` | same |
| `postsCount`, `photosCount`, `videosCount` | `posts_count`, `photos_count`, `videos_count` | same |
| `isVerified`, `joinDate` | `is_verified`, `joined_at` | same |
| `mediasCount`, `favoritesCount`, `isPerformer`, `lastSeen` | `extra` JSON (allow-listed) | `medias_count`, `favorites_count`, `is_performer`, `last_seen_at` |
| revision, or fetch time in ms | `revision` | `revision` |

A field that is missing or has the wrong type is left out, and the stored value is kept; it is never guessed. For the extras this is per key: they are merged into the stored JSON in the same conditional UPDATE (`extra = COALESCE(extra, '{}') || new`). So a response with only `mediasCount` updates that key and keeps the others.

**Live setup** (not needed for anything else):
1. The rules file is a JSON file with the published "dynamic rules" (`static_param`, `checksum_indexes`, `checksum_constant`, `prefix`/`suffix` or `format`, `app_token`). Community projects such as DATAHOARDERS/dynamic-rules publish it, and it rotates. It is **not** in the repo.
2. Put it at `storage/app/onlyfans-rules.json`. That's the default; the project directory is mounted in the containers, so they see it at `/var/www/html/storage/app/onlyfans-rules.json`. Or set `ONLYFANS_RULES_PATH` to a path the containers can see.
3. Check it: `./vendor/bin/sail artisan onlyfans:fetch <username>`. A 401 there means the rules are out of date.
4. Run the workers on it: `REFRESH_SOURCE=onlyfans ./vendor/bin/sail up -d`, then `./vendor/bin/sail artisan profiles:track <username> --now`.
- **A live profile is retrieved and stored through the service** (`evidence/live-refresh.txt`):
  1. With the workers on `REFRESH_SOURCE=onlyfans`, `profiles:track madison420ivy --now` queued one refresh.
  2. A Horizon job made one signed guest call (HTTP 200, 677ms), and the parser validated the response.
  3. The conditional write stored the profile, and the call was recorded as `success`.
  4. The claim was cleared, and the next refresh was set 24h out (likes are above 100,000).
  5. The profile is served at `GET /api/profiles/madison420ivy` and found by Scout search.
  6. After the full field coverage was added, a second live refresh (HTTP 200, 664ms) stored every covered column and extra. Only `last_seen_at` is null, because the live payload sends `lastSeen: null`.

  No cookie and no `/init` call were needed.
- **One-off check:** `onlyfans:fetch` fetches and validates one profile without storing it (`evidence/live-fetch-php.txt`). The Python spike that came first is in `evidence/live-fetch.md`.
- Evidence files record outcomes, sizes and which fields were present, never the profile's values. The incident work and the workloads run against the fake upstream, which can produce 429s, 500s and format changes on demand.
- **Scout:** `Profile` is `Searchable` with the database engine, which searches `username`, `name` and `about` with `ILIKE` on Postgres. `SCOUT_QUEUE=false`: the database engine has no separate index to update, so queued sync jobs would do nothing.

## Assumptions

- An **account** is the upstream identity (credential and rate-limit bucket). Rate limits, cooldowns and isolation apply per account. Each username is tracked by one account.
- An **attempt** is one upstream HTTP call. Jobs held back by a cooldown, the concurrency cap or the overlap lock are **deferrals**, not attempts.
- `likes` must be a JSON integer of 0 or more. Numeric strings are rejected (a strict choice).
- Revisions only increase. Where the real API has none, fetch time stands in for it.
- The 429s with no Retry-After and the empty 500s come from the brief. The fake upstream reproduces them, and Retry-After is honoured when it is sent.

## What this does not prove

- Only `kill -9` between the write and the acknowledgement was tested. A crash in the middle of a transaction, a network split between app and Redis, Redis failover or data loss, and a real out-of-memory kill were not.
- The throughput numbers come from one laptop (4 workers, fake upstream). The scaling section is reasoning, not a load test.
- The live path was exercised with three single guest requests for one profile: one `onlyfans:fetch` and two Horizon refreshes. That doesn't show sustained live operation. Signing rules rotate, so a live run tomorrow may need new rules. I haven't tested the real API's rate limits or its responses under load.
- The repair finds damage only through `refresh_attempts`. A system without that table would need backups or point-in-time recovery to find the last valid values.
- **Live account isolation isn't connected.** On the real API, every account shares one identity: guest requests, plus one optional cookie from `.env`. `accounts.credential` is modelled and encrypted but not used. So the per-account cooldowns, pauses and caps are proven on the fake upstream's separate account buckets, but they don't map to real upstream identities yet. Connecting them means passing the account's credential into `ProfileSource::fetch`.
- The live revision is the fetch time, so the live ordering guarantee is weaker than the one the revision tests prove (section 8).
- The fairness fix trades worker capacity for churn: deferrals are cheap but frequent. It hasn't been measured beyond 4 workers.

## Map

```
app/Refresh/            RefreshProfile (the fix), LegacyRefreshHandler (the incident)
app/Parsing/            ProfileResponseParser and format strategies
app/Persistence/        ProfileWriter (conditional write), ProfileRegistry, AttemptRecorder
app/Scheduling/         DispatchDueProfiles, CompleteRefresh (tiers, backoff)
app/Queue/              RetryPolicy, AccountThrottle, middleware (gate, funnel, log context)
app/Jobs/               RefreshProfileJob
app/Recovery/           RepairCorruptedProfiles
app/Sources/            FakeUpstreamSource, OnlyFans/ (OnlyFansSource, signer, rules)
app/Workload/           PrepareWorkload, QueueSampler, WorkloadReporter
app/FakeUpstream/       scripted fake upstream (scenarios in Redis, fixtures)
tests/                  289 tests: Unit/ and Feature/ per area; Incident/ holds the characterization and regression suites
evidence/               red and green runs per step, before/after and fairness workloads, crash replay, recovery, live fetch and refresh
PLAN.md                 the plan, decisions and per-step notes
AI.md                   how AI was used
```
