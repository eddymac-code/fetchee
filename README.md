# Fetchee — resilient profile refresh service

Laravel 13 / PHP 8.3+, MySQL, Redis, Horizon and Laravel Scout. This is a small data-ingestion exercise: fetch a profile, validate the upstream response, preserve the last known-good data, and process refreshes asynchronously.

> **Provider scope:** the assessment is implemented against a deterministic local fake upstream. OnlyFans does not publish a general-purpose public developer API. This repository does not reverse-engineer private OnlyFans endpoints, automate login, or require Apify. Fans API itself documents a public-profile endpoint (`GET /api/profiles/{username}`) on its own service; that is a third-party provider API, not a direct OnlyFans API. Its docs describe 24-hour public-profile caching (cache hits cost zero credits; an uncached upstream request costs one credit) and a 60-request/minute Free-plan limit. Its documented response wraps profile fields in `data` and exposes `favoritedCount`, while the assessment fixtures require a strictly increasing upstream `revision`; the public-profile endpoint documentation does not promise such a revision. I therefore have not pretended a local timestamp is an upstream version or wired this endpoint into the revision-protected writer. See the official [profile endpoint](https://docs.fansapi.com/api-reference/public-profiles/get-profile-details), [credit/cache rules](https://docs.fansapi.com/introduction/essentials/credits), and [rate limits](https://docs.fansapi.com/introduction/essentials/rate-limits) before using a key.

## 1. Failure reproduced

The deliberately broken `BrokenRefresh` handler reproduces the incident:

- It reads `likes` only from the top level.
- It defaults a missing `likes` value to zero.
- It treats every HTTP response, including 429 and 500, as a successful refresh.

The changed upstream fixture returns `profile.likes` instead. The broken handler therefore writes zero over the last valid value of 120,000 and updates `last_success_at`. A completed queue job only proves the handler returned; it does not prove valid data was accepted.

## 2. Fix and invariants

- `Payload` accepts both `{likes, revision}` and `{profile: {likes}, revision}`.
- The parser requires an explicit non-negative whole-number count (integer JSON number, integral numeric JSON float, or digit-only integer string); zero is valid. Missing, negative, fractional, boolean and non-numeric values are rejected.
- The complete response is preserved in `profiles.data`; queryable fields such as `likes` and `revision` are stored separately.
- The write uses a conditional SQL `UPDATE`: incoming revision must be greater than the stored revision. Equal revisions are unchanged; older revisions are stale and cannot overwrite newer data.
- The profile's last attempt, last accepted refresh and latest failure are separate fields.
- HTTP 429 honors numeric or HTTP-date `Retry-After`; if absent/invalid it uses exponential backoff with jitter. A shared cooldown key is scoped to `accountKey`.
- HTTP 5xx, 408/425 and connection/timeouts retry within a bounded failure count and time window. Other 4xx and malformed successful responses fail without changing valid profile data.
- Each actual upstream request is recorded in `refresh_attempts`.
- A completed `refresh_run` is an idempotency guard: a redelivered job whose database work already committed returns without making another upstream request.
- `profiles:schedule` atomically claims a `pending_until` lease before dispatching, preventing repeated scheduler invocations from scheduling the same due profile.

### Queue isolation

There are two Redis queues and two fixed Horizon pools:

| Queue | Horizon pool | Workers | Purpose |
|---|---|---:|---|
| `profiles.normal` | `normal-profiles` | 2 | Healthy/ordinary refreshes |
| `profiles.throttled` | `throttled-profiles` | 1 | Known rate-limited account workload |

The workload command places the limited account in the throttled queue and the healthy account in the normal queue. Thus a rate-limited burst cannot consume the workers reserved for healthy work. `WithoutOverlapping` additionally serializes work sharing the same `accountKey`.

For a real provider, `accountKey` must represent the actual rate-limit scope (for example, one connected session or credential), not blindly the profile username. The two-lane arrangement is a small demonstration, not a complete fair scheduler for millions of accounts. A production design would dynamically classify account queues or use a fair dispatcher/partitioning strategy.

## 3. Setup

Create two MySQL databases:

```sql
CREATE DATABASE fetchee CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE DATABASE fetchee_test CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
```

Copy `.env.example` to `.env`, set your local MySQL credentials, then:

```bash
composer install
cp .env.example .env   # if .env does not already exist
php artisan key:generate
php artisan migrate
```

The example environment assumes MySQL on port `3307` and Predis. Adjust the port if your MySQL server listens elsewhere. Ensure Redis is running and reachable at the configured host/port.

The test suite uses `fetchee_test`; verify `DB_PORT`, `DB_HOST`, `DB_USERNAME` and `DB_PASSWORD` in `phpunit.xml`/environment before running tests. It deliberately does not run migrations against `fetchee`.

```bash
php artisan test
```

Scout uses its database engine (`SCOUT_DRIVER=database`), so no external search service is required. Example:

```bash
php artisan tinker
>>> App\\Models\\Profile::search('madison')->get();
```

## 4. Run the queue and reproduce the workload

Terminal 1:

```bash
php artisan horizon
```

Terminal 2 (optional scheduler loop):

```bash
php artisan schedule:work
```

Terminal 3 — reproduce the broken handler first:

```bash
php artisan profiles:workload --broken
php artisan profiles:report
```

Expected data bug: the limited profile can be written as zero because its upstream response is HTTP 429 with an empty body; the healthy profile receives the new response shape but the broken handler also reads zero from the top level. Both jobs are incorrectly marked successful.

Then run the corrected workload:

```bash
php artisan profiles:workload
php artisan profiles:report
```

The default workload dispatches 20 jobs for `limited` and 5 for `healthy`; the fake upstream rate-limits `limited` for 20 seconds. Healthy jobs are assigned to the normal pool and continue while the limited queue is cooling down. Run `profiles:report` during the rate-limit window and again after it clears. The report shows per-profile job outcomes, upstream attempts per success, oldest outstanding queue-wait age, queue sizes and stored profile values.

You can adjust the local workload:

```bash
php artisan profiles:workload --limited-jobs=8 --healthy-jobs=3 --rate-limit-seconds=8
```

Inspect structured logs:

```bash
grep 'refresh\.' storage/logs/laravel.log
```

Open Horizon at `/horizon` in local development to inspect the two supervisors and queues.

## 5. Timeout relationship

Configured values:

- HTTP request timeout: 10 seconds (connect timeout 3 seconds).
- Job timeout: 75 seconds.
- Horizon worker timeout: 80 seconds.
- Redis `retry_after`: 120 seconds.
- Overlap lock expiry: 90 seconds.

The job timeout is below the worker timeout; the worker should be terminated before Redis makes an unacknowledged reservation available again. The worker timeout is below `retry_after`. The overlap lock expires after the worker timeout but before Redis redelivery. Keep these values ordered if any timeout changes. The HTTP timeout should remain comfortably below the job timeout.

The job has a Laravel delivery-attempt ceiling of 20 because delayed releases count as queue attempts. The domain retry limit is separately capped at five failed upstream attempts and a ten-minute window. This avoids confusing queue deliveries (including cooldown releases) with actual HTTP attempts.

## 6. Evidence to record before submission

Do not invent benchmark numbers. Run the same workload before and after the fix and fill in this table from `profiles:report`, Horizon and the database:

| Measure | Broken handler | Corrected handler |
|---|---:|---:|
| Healthy account successful refreshes | TODO | TODO |
| Limited account successful refreshes | TODO | TODO |
| Upstream attempts per successful refresh | TODO | TODO |
| Oldest outstanding queue-wait age (seconds), during burst | TODO | TODO |
| Healthy account completion time | TODO | TODO |
| Stored `limited` likes/revision | TODO | TODO |
| Stored `healthy` likes/revision | TODO | TODO |

Also paste the actual `php artisan test` summary and a small, redacted log excerpt showing a 429/cooldown, healthy-account completion, and limited-account recovery. Confirm database values directly:

```bash
php artisan tinker
>>> App\\Models\\Profile::query()->orderBy('username')->get(['username','likes','revision','last_attempt_at','last_success_at','last_error']);
```

The workload is intentionally small and local. It is evidence of behaviour under the chosen scenario, not proof of 50-million-jobs/day capacity.

## 7. Replay / crash test limits

The replay regression test invokes the same job handler a second time after its transaction has committed. It verifies the finished-run guard prevents a second HTTP request and preserves the profile, revision and successful-refresh timestamp.

It does **not** kill a real Horizon worker or prove Redis reservation expiry/redelivery. A stronger manual experiment would add a temporary pause after the database commit, kill the worker process before acknowledgement, wait beyond `retry_after`, and verify redelivery. Do not leave that fault injection in the submitted production path.

## 8. Scaling: 50 million jobs/day

50,000,000 / 86,400 is approximately 579 jobs/second on average. It says nothing about peak arrivals or job duration. Before capacity planning, measure:

- Peak and burst arrival rates, per queue and per account.
- Job duration distributions (p50/p95/p99), queue wait, active concurrency and worker utilization.
- Retry amplification and attempts per accepted refresh.
- Upstream quota/rate-limit scope, 429 frequency, provider latency and largest accounts.
- MySQL write throughput, query latency, lock waits, connection saturation, indexes and replication lag.
- Redis memory, command latency, queue depth, delayed/reserved jobs and connection count.

Likely early bottlenecks are upstream quotas/latency and the database write path, not PHP memory alone. The first change should be driven by measurements: validate whether the upstream offers a supported bulk endpoint; otherwise apply controlled per-account concurrency, fair queue partitioning and horizontal worker scaling. Then benchmark database write batching/partitioning and retention for `refresh_runs`/`refresh_attempts`. Do not claim this local workload proves 50M/day.

## 9. Production incident plan

**First 15 minutes**

1. Check Horizon: queue age/depth, active workers, failed jobs and worker restarts. Compare normal and throttled queues.
2. Check upstream status-code/latency rates, request volume and the actual response body/schema for one affected profile (redact credentials and personal data).
3. Compare profile `likes`, `revision`, `last_success_at`, `last_attempt_at` and error history. Identify rows changed to zero or regressed since the incident began.
4. Pause affected refresh scheduling or isolate the failing account/provider. Keep serving last-known-good database data; do not accept malformed responses.
5. Preserve a database backup/snapshot and collect representative logs/fixtures before changing code.

**Rollout**

Deploy validation and conditional revision writes first; run migrations; restart Horizon gracefully (`php artisan horizon:terminate` under the process manager); canary a small set of profiles; verify accepted revisions and timestamps; then increase traffic gradually. Keep the invalid-response guard enabled throughout.

**Rollback**

Rollback application code if it causes sustained job failures, unexpected schema errors or materially worsens queue age, but do not roll back to the known broken parser while it can overwrite valid likes. Pause scheduling, preserve the database, and use a hotfix/feature flag that rejects unrecognized payloads until a safe parser is restored.

**Recovery verification**

Confirm normal accounts continue refreshing, oldest waiting age declines, retry amplification falls, `last_success_at` advances only on accepted data, revisions never decrease, sampled profile data matches the authorized upstream source, and no valid likes values were replaced by defaults.

## 10. Remaining limits

- No live OnlyFans provider is implemented: there is no documented public OnlyFans developer API to target. The assessment fixtures define the provider contract.
- No production load test or memory benchmark has been run.
- The two queue lanes demonstrate isolation for the supplied two-account workload; production needs account-to-rate-limit-scope mapping and fair dynamic dispatch.
- The replay test simulates duplicate handler invocation, not an actual process crash/Redis redelivery.
- Alert delivery and long-term retention/partitioning are not implemented.
- `refresh_runs` and `refresh_attempts` need a retention policy at scale.

## 11. Time spent

Fill in actual time spent before submission: TODO.
