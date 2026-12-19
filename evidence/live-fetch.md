# Live fetch spike: onlyfans.com/madison420ivy

Date: 2026-12-19. Requests sent from the `horizon` container with `curl`, a desktop Chrome User-Agent, and no cookies or credentials.

## Results

| Request | Result |
|---|---|
| `GET https://onlyfans.com/api2/v2/users/madison420ivy` (no signing headers) | `400`, 65-byte JSON body: `{"error":{"code":0,"message":"Something went wrong. [29141B1D]"}}`, in about 0.5s |
| `GET https://onlyfans.com/api2/v2/init` (no signing headers) | `400`, same error body. Cloudflare sets `__cf_bm` and `_cfuvid` cookies, and the server sets a guest `sess` cookie (10-day expiry). |
| `GET https://onlyfans.com/madison420ivy` (HTML page) | `200`, 17.7 KB. A single-page-app shell, `<title>OnlyFans</title>`, with no profile data in the HTML. |

## What this means

- The profile data is only available from the `api2` JSON API. The HTML page doesn't contain it.
- The API rejects requests without its per-request signing headers (`sign`, `time`, `app-token`, `user-id`, `x-bc`). The rejection is a `400` with a generic message, not a `401` or `403`. The source adapter must treat this `400` body as "request not accepted" (an account or credential problem), not as a malformed profile and not as a success.
- The signing rules change often. Community projects publish them; the most recent copy found was last updated 2026-11-21, so it may already be out of date.
- A signed guest request (`user-id: 0`) **does** return the public profile. See the next section.

## Signed guest requests

A throwaway Python script (`evidence/spike_sign.py`, run as `python3 spike_sign.py rules.json`) signed one request per published rule set, with no login and `user-id: 0`. It used the published dynamic-rules algorithm: `sha1(static_param \n time_ms \n path \n user_id)`, a checksum over chosen hash characters, and `prefix:hash:hex(checksum):suffix`.

| Rules | `/api2/v2/init` | `/api2/v2/users/madison420ivy` |
|---|---|---|
| DATAHOARDERS/dynamic-rules (last commit 2026-11-21) | `200`, 6,573 B | `200`, **3,990 B** JSON profile |
| rafa-9/dynamic-rules (last commit 2026-09-09) | `200`, 6,573 B | `200`, 3,990 B JSON profile |

The profile response includes (among about 80 keys): `id`, `name`, `about`, `avatar`, `header`, `favoritedCount`, `postsCount`, `photosCount`, `mediasCount`, `isVerified`, `joinDate`, `lastSeen` and `location`. It has **no `revision` field**.

Both rule sets worked, including the one that's three months old. So either the server doesn't check every part of the signature for guest requests, or those parts haven't changed. That wasn't investigated further.

Only key names and sizes were recorded. No profile values were stored.

## Consequences for the build

- **Likes:** in the real API they're `favoritedCount`. `OnlyFansFormat` maps that field to `likes`.
- **Revision:** the real API has no revision, so the plan's `observedRevision` (fetch time in milliseconds) is needed.
- **Memory:** a 4 KB body is tiny. Memory per fetch isn't the concern; the number of concurrent jobs is.
- **Signer:** `App\Sources\OnlyFans\DynamicRulesSigner` reimplements the signer in PHP. Its tests check it against vectors produced by the Python signer that got the `200` responses.
- **Rules file:** read from `ONLYFANS_RULES_PATH` (default `storage/app/onlyfans-rules.json`, gitignored). No real rules are committed.
- `OnlyFansSource` needs a signing step behind its own interface (`RequestSigner`), so rules can be replaced without touching the adapter, and so tests can fake it.
- The incident exercise (steps 3 to 6) runs entirely against the fake upstream, which doesn't depend on any of this.
- The README will state plainly whether a live profile fetch worked.

## Step 7: one live fetch through the PHP adapter

`php artisan onlyfans:fetch madison420ivy` sent one signed guest request through `OnlyFansSource`, `DynamicRulesSigner` and `ProfileResponseParser`, with no cookie and no `/init` call first. The result was `HTTP 200, 3990 bytes, 769 ms`, and the response parsed as a valid profile (likes from `favoritedCount`, revision = fetch time in ms). Only the status, size and the names of the parsed fields were printed; no values were stored. Output: `evidence/live-fetch-php.txt`.
