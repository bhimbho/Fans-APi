# Incident reproduction: the legacy handler

`App\Refresh\LegacyRefreshHandler` (`REFRESH_HANDLER=legacy`) reproduces the broken integration from the brief:
- it reads `likes` from the top level of the JSON and defaults a missing value to 0
- it marks every response as a successful refresh
- it retries 429 and 5xx inside the job by sleeping on the worker (1 to 5 s, up to 5 retries)
- it uses the HTTP client's default 30 s timeout

The starting state is the brief's last valid profile: `madison420ivy`, 120,000 likes, revision 10.

## What the broken handler does

These are pinned by the characterization tests in `tests/Feature/Incident/LegacyHandlerTest.php`, which all pass.

| Upstream sends | Stored result | Recorded as | Correct result |
|---|---|---|---|
| New format: `profile.likes = 121000`, revision 11 | **likes 0**, revision 11 | `success` | likes 121,000, revision 11, success |
| HTTP 500 with an empty body (every retry) | **likes 0, revision null, name null**: the profile is wiped | `success` after 6 calls and 5 sleeps | data kept, failure recorded, not a success |
| 429 twice, then the old format | likes 120,000 | `success`, but the worker **slept twice** inside the job | no sleeping on the worker; retry later with a delay |
| 429 on all 6 calls | **likes 0** | `success` after 5 sleeps | data kept, rate limit recorded |
| Revision 10 arriving after revision 11 | **likes 120,000, revision 10**: newer data overwritten | `success` | revision 11 kept, recorded as `stale_revision` |
| The same response twice | unchanged | **two `success` rows** | one `success` and one `duplicate` |
| `likes` field missing | **likes 0** | `success` | rejected as `malformed`, data kept |

In every case the queue job would complete normally. A completed job tells you nothing about whether the profile was actually refreshed.

## The failing regression tests

`tests/Feature/Incident/RefreshRegressionTest.php` states the correct behaviour and runs against the configured handler. With the legacy handler, 6 of its 7 tests fail (raw output in `evidence/before-tests.txt`):

| Test | Fails with |
|---|---|
| `the_new_nested_format_is_accepted` | 0 is not 121000 |
| `a_500_with_an_empty_body_keeps_the_last_valid_data_and_is_not_a_success` | 0 is not 120000 |
| `a_missing_likes_field_is_rejected_and_keeps_the_last_valid_data` | 0 is not 120000 |
| `an_older_revision_arriving_last_does_not_overwrite_newer_data` | 120000 is not 121000 |
| `the_same_response_applied_twice_is_a_duplicate_not_a_second_success` | 0 is not 121000 (the format bug hits first) |
| `a_rate_limit_does_not_block_the_worker_with_sleeps` | expected 0 sleeps, found 1 |

`the_old_format_is_still_accepted` passes. The legacy handler does read the old format correctly; the fix must keep that working.

## Notes
- Every upstream call is recorded in `refresh_attempts` by the shared `AttemptRecorder`, in both legacy and fixed mode, so the before/after numbers are measured the same way. That recording is instrumentation, not part of the fix.
- The unique index on `profiles.username` exists from the first migration, so the legacy setup can't create duplicate profiles in this reproduction. The brief's duplicate-profile requirement is covered in step 4.
