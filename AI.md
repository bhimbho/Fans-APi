# How AI was used

## Tools

- **Claude Code** (Anthropic, Claude Opus model) in VS Code, for the whole task: the plan, code, tests, running commands in the containers, and drafting these documents.
- No other AI tools.

## How the work was split

I set the direction and the constraints. The AI did most of the typing and running.

Decisions I made, several of them overriding the AI's first approach:
- **Containers.** The first setup used PHP and MySQL installed on the host. I changed that to PHP 8.5, Postgres and Redis in containers, then Laravel Sail, so nothing depends on the host machine.
- **The plan came first.** The plan went into `PLAN.md` before any code. I asked for the right design patterns and DTOs, had the plan reviewed, and then had the review's findings fixed in the plan.
- **Test-first, one step at a time.** For every step, the AI wrote the tests first, saved the failing run (`evidence/stepN-red.txt`), implemented, and saved the passing run (`stepN-green.txt`). Each step was committed and pushed before the next began.
- **Commits are mine:** no AI co-author lines.

## What was checked, and how

- **Behaviour.** Every requirement has a test (289 in total). The broken handler's behaviour is pinned by characterization tests that pass against it. The correct behaviour is pinned by a regression suite that fails on the broken handler and passes on the fix.
- **Real runs, not just tests.** Several bugs only appeared under real Horizon workers, real Redis and real timing, so each claim in the README is backed by a run whose output is saved in `evidence/`:
  - the before/after workload
  - a `kill -9` crash replay
  - the full incident → repair → recovery flow
  - a live OnlyFans profile fetched and stored through the service by a Horizon job
- **Reading the framework source.** I didn't rely on what the AI remembered about Laravel. Specific behaviours were checked in `vendor/`:
  - Horizon's `pushedAt` survives a release
  - the concurrency limiter counts whole seconds and polls with `Sleep`. That's why the middleware now calls `block(0)` and releases the job instead of waiting.
  - Scout's database engine uses `ILIKE` on Postgres
  - Laravel calls `setUp{Trait}` on test traits automatically

## Wrong suggestions and mistakes that were caught

These are real mistakes from this task: the AI's, or the first version of a design. Each was caught by a test, a real run or a check like those above:

1. **Host-installed PHP and MySQL** for setup. Replaced with containers (my call).
2. **A test that couldn't fail.** "Route not registered when disabled" passed even while the route existed: `Route::has` looks names up lazily. It was rewritten to check the registered URIs, with a positive case added.
3. **A PHP fatal error,** "cannot use argument unpacking after named arguments". This happened twice, in the parser and in the queue sampler.
4. **A retry-policy test** that asserted a cap in a way that couldn't catch a wrong cap.
5. **A scripted find-and-replace** that widened a SQL subquery to two columns, which broke the dispatcher. The test suite caught it.
6. **Horizon started 1 worker instead of 4.** With `balance=false`, Horizon still autoscales from `minProcesses`, so min and max are now pinned to 4.
7. **A workload-report test fixture that was silently wrong:** `created_at` isn't fillable, so every timing came out as 0.
8. **A misleading headline metric.** The queue-wide "oldest waiting job" got *worse* under the fix. Per-account ages were added, and they showed the fix working.
9. **The per-account worker cap was throttling the healthy account itself.** Jobs were put back for 1–3s while a fetch takes 30ms. The workload numbers exposed it. My fix, waiting up to 2s for a slot, was itself wrong; see item 16.
10. **A crash could lose the record of a successful write.** The `kill -9` demo showed a `duplicate` row with no `success` row before it. The profile write and its attempt row now commit in one transaction.
11. **`range(1, 0)` returns `[1, 0]` in PHP,** so asking for 0 profiles created some.
12. **The fix alone couldn't recover the data.** The legacy handler stored likes 0 *at revision 11*, so the fixed handler treated revision 11 as a duplicate. The tests never showed this, because each workload starts from revision 10. It was found while writing the recovery section, confirmed with a test, and solved with `profiles:repair`, which was then verified end to end.
13. **The legacy reproduction never closed its claims.** A note in the evidence claimed it did. The recovery run showed otherwise, and the handler now behaves like the brief's "marks every response successful".
14. **Gaps found by an outside review of an earlier commit:**
    - At that commit the real OnlyFans source, Scout, README.md and AI.md weren't finished yet.
    - `workload:run` cleared the *shared* refresh queue, so it could discard real work. The workload now runs on its own queue, dispatches only its own profiles, and refuses to run in production.
    - The live path had only been tested as a standalone fetch. It now runs end to end through a queued refresh that stores the profile.
15. **Two wrong claims in the README draft:**
    - that a 30s HTTP timeout exceeds the 60s `retry_after` (it's the in-job retries that do)
    - a setup command naming a Docker image (`laravelsail/php85-composer`) that doesn't exist

16. **Nine correctness bugs found by a second outside review (of commit 1df6531).** Each was fixed test-first: a failing test came first, and the old code turned it red.
    - **Repair overwrote real zeros.** `profiles:repair` treated every legacy zero as damage and restored old likes. An explicit 0 is valid data. Repair now acts only on evidence: an error status is certain damage, while an HTTP 200 zero is re-checked against the upstream, with the data left as it is.
    - **Repair left abandoned claims in place,** so those profiles were never dispatched again. It now clears a claim when no job holds the profile's unique lock.
    - **A body that failed mid-stream skipped the retry and record path.** It is now a `ConnectionException` (timeout, retried, attempt recorded), and the stream is always closed.
    - **The slot-wait blocked workers.** With slow requests, the healthy account waited 20s behind the busy one. A job that finds no slot is now released at once, and the workers' idle sleep went from 3s to 0.5s. Measured before and after in `evidence/fairness-*.txt`.
    - **Cooldown race:** reading and then setting the cooldown's TTL let two workers shorten each other's cooldown. It is now one Lua script.
    - **The retry cap skipped account protection:** a 429 or 401 on a job's last attempt didn't cool down or pause the account.
    - **Old workload reports mixed runs,** because the next run replaces the accounts. Reports are now stored when a run finishes.
    - **`$e->reason` was used as a property** where it's a method, so the diagnostic printed nothing useful.
    - **A nested `profile.username` wasn't checked** against the requested user.
    - The same review asked for full field coverage, live setup instructions, and plain statements of the live limits: one shared identity, and fetch time as the revision. These are now in the README.
17. **A test I wrote that couldn't fail.** The fork-based cooldown race test passed on the old code too. I kept it as a stress check and added a deterministic one, which asserts the cooldown is exactly one Redis command (`eval`).
18. **Two more bugs found by a third review (of commit 27a75b7):**
    - **Repair restoration ignored valid zeros:** it only restored history with likes above 0. Example: 120000 at rev 10, then a validated 0 at rev 11, then a legacy 500 wipe. This was restored to 120000. It now restores the latest demonstrably valid state, including 0, and looks before the *latest* damage, not the first.
    - **A response with only some extras erased the rest:** the extra JSON was replaced whole. It is now merged key by key in the same conditional UPDATE.

    Both were fixed test-first (`evidence/review3-red.txt`, then `review3-green.txt`). One test was red only for a test-setup reason at first: the test source's clock was pinned to one ms, so the second fetch was a duplicate. It was fixed before it counted as red.
19. **A stale scheduler found while testing the setup instructions.** I followed the README's own incident-and-recovery steps. The repair applied, but nothing was re-fetched. The scheduler container had started two minutes before the project was renamed and had never restarted. So its `schedule:work` parent still passed the old default name to every child command, which queued jobs under the `laravel-` Redis prefix while Horizon read `fans-api-`. I confirmed it from the container start time, the rename commit and the stranded jobs' `pushedAt`. The scheduler was restarted and the steps re-run (45 of 45 recovered). The README now says to restart every container after a config change, and the production plan says to restart the scheduler on deploy. The 60-minute stale-claim recovery would have re-dispatched those jobs later anyway.

## What was not verified

- Live account isolation: on the real API every account shares one identity, so per-account protection is only proven on the fake upstream.
- Crashes other than `kill -9` between the write and the acknowledgement: a crash mid-transaction, a network split from Redis, Redis failover, and real out-of-memory kills.
- Performance beyond one laptop with 4 workers. The 50M/day section is reasoned, not load-tested.
- The real API beyond three single guest requests for one profile. I didn't test rate limits, signing-rule rotation, or logged-in sessions.
- The AI-drafted prose in `README.md`, `PLAN.md` and this file was checked against the code and the evidence files. Any number not backed by a file in `evidence/` should be treated as an estimate. That applies mainly to the scaling section.
