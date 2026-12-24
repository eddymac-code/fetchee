# Fetchee — Resilient Profile Refresh Service

Laravel 13 / PHP 8.3+, MySQL, Redis, Horizon and Laravel Scout.

Fetchee is a profile data-ingestion service designed to fetch upstream profile data, validate responses, preserve the last known-good data, and process refreshes asynchronously.

## Provider scope

The assessment uses a deterministic local fake upstream.

OnlyFans does not publish a general-purpose public developer API. This project does not reverse-engineer private OnlyFans endpoints, automate login, or require Apify.

Fans API documents a public-profile endpoint (`GET /api/profiles/{username}`) on its own service. This is a third-party provider API, not a direct OnlyFans API.

Its documentation describes:

- 24-hour public-profile caching.
- Zero credits for cache hits and one credit for an uncached upstream request.
- A 60-request/minute Free-plan rate limit.
- Profile data wrapped in `data`, including a `favoritedCount` field.

The documented public-profile endpoint does not guarantee a monotonically increasing upstream `revision`, which is required by the assessment's revision-protected writer. A local timestamp is not treated as an upstream revision.

Relevant documentation:
- [Profile endpoint](https://docs.fansapi.com/api-reference/public-profiles/get-profile-details)
- [Credit and cache rules](https://docs.fansapi.com/introduction/essentials/credits)
- [Rate limits](https://docs.fansapi.com/introduction/essentials/rate-limits)

## 1. Failure reproduction

The deliberately broken `BrokenRefresh` handler reproduces the original incident:

- Reads `likes` only from the top level of the response.
- Defaults a missing `likes` value to zero.
- Treats every HTTP response, including 429 and 500, as a successful refresh.

The changed upstream fixture returns `profile.likes` instead. Consequently, the broken handler writes zero over the last valid value of 120,000 and updates `last_success_at`.

A completed queue job only confirms that the handler returned. It does not establish that valid data was received or persisted.

## 2. Fixes and data integrity

The corrected implementation enforces the following invariants:

- `Payload` accepts both `{likes, revision}` and `{profile: {likes}, revision}` response formats.
- The parser requires an explicit, non-negative whole-number count. Supported values include integer JSON numbers, integral numeric JSON floats, and digit-only integer strings.
- Zero is valid. Missing, negative, fractional, boolean and non-numeric values are rejected.
- The complete upstream response is preserved in `profiles.data`. Queryable fields such as `likes` and `revision` are stored separately.
- Profile updates use a conditional SQL `UPDATE`. An incoming revision must be greater than the stored revision.
- Equal revisions are treated as unchanged. Older revisions are stale and cannot overwrite newer data.
- The last attempt, last accepted refresh and latest failure are tracked separately.
- HTTP 429 responses honour numeric or HTTP-date `Retry-After` values. If the header is absent or invalid, exponential backoff with jitter is used.
- A shared cooldown key is scoped to `accountKey`.
- HTTP 5xx, 408/425 and connection or timeout failures are retried within a bounded failure count and time window.
- Other 4xx responses and malformed successful responses fail without changing valid profile data.
- Every actual upstream request is recorded in `refresh_attempts`.
- A completed `refresh_run` acts as an idempotency guard. A redelivered job whose database work has already committed returns without making another upstream request.
- `profiles:schedule` atomically claims a `pending_until` lease before dispatching, preventing repeated scheduler invocations from scheduling the same due profile.

### Queue isolation

Two Redis queues are configured with separate Horizon worker pools.

| Queue | Horizon pool | Workers | Purpose |
|---|---|---:|---|
| `profiles.normal` | `normal-profiles` | 2 | Healthy and ordinary refreshes |
| `profiles.throttled` | `throttled-profiles` | 1 | Known rate-limited account workload |

The workload command places the limited account in the throttled queue and the healthy account in the normal queue. This prevents a rate-limited burst from consuming workers reserved for healthy workloads.

`WithoutOverlapping` additionally serializes work sharing the same `accountKey`.

For a real provider, `accountKey` must represent the actual rate-limit scope, such as a connected session or credential. It should not automatically be assumed to be the profile username.

The two-queue arrangement demonstrates isolation for a small workload. A production system handling millions of accounts would require dynamic account classification or a fair dispatcher and partitioning strategy.

## 3. Setup

Create the application and test databases:

```sql
CREATE DATABASE fetchee CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE DATABASE fetchee_test CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
```

Copy `.env.example` to `.env` and configure the local MySQL credentials.

```bash
composer install
cp .env.example .env   # if .env does not already exist
php artisan key:generate
php artisan migrate
```

The example environment assumes MySQL on port `3307` and Predis. Adjust the port if the local MySQL server listens elsewhere.

Ensure Redis is running and reachable at the configured host and port.

The test suite uses `fetchee_test`. Verify `DB_PORT`, `DB_HOST`, `DB_USERNAME` and `DB_PASSWORD` in `phpunit.xml` or the test environment before running tests. Tests should not run migrations against the development database.

Run the test suite:

```bash
php artisan test
```

Laravel Scout uses its database engine (`SCOUT_DRIVER=database`), so no external search service is required.

Example search:

```bash
php artisan tinker
>>> App\Models\Profile::search('madison')->get();
```

## 4. Running the queue and reproducing the workload

Start Horizon in the first terminal:

```bash
php artisan horizon
```

Optionally start the scheduler in a second terminal:

```bash
php artisan schedule:work
```

### Reproduce the broken handler

Run the broken workload:

```bash
php artisan profiles:workload --broken
php artisan profiles:report
```

Expected behaviour:

- The limited profile can be written as zero because its upstream response is HTTP 429 with an empty body.
- The healthy profile receives the new response shape, but the broken handler also reads zero because it only checks the top-level field.
- Both jobs are incorrectly marked successful.

### Run the corrected handler

```bash
php artisan profiles:workload
php artisan profiles:report
```

The default workload dispatches:

- 20 jobs for `limited`.
- 5 jobs for `healthy`.

The fake upstream rate-limits `limited` for 20 seconds. Healthy jobs are assigned to the normal pool and continue while the limited queue is cooling down.

Run `profiles:report` during the rate-limit window and again after it clears.

The report includes:

- Per-profile job outcomes.
- Upstream attempts per successful refresh.
- Oldest outstanding queue-wait age.
- Queue sizes.
- Stored profile values.

The workload can be adjusted:

```bash
php artisan profiles:workload --limited-jobs=8 --healthy-jobs=3 --rate-limit-seconds=8
```

Inspect structured logs:

```bash
grep 'refresh\.' storage/logs/laravel.log
```

Horizon is available at `/horizon` in local development. It provides visibility into the configured supervisors and queues.

### Observed workload results

The following results were obtained from the local workload.

| Measure | Broken handler | Corrected handler |
|---|---:|---:|
| Limited jobs successful | 20 | 20 |
| Healthy jobs successful | 5 | 5 |
| Limited upstream attempts | 20 | 24 |
| Healthy upstream attempts | 5 | 5 |
| Limited attempts per success | 1.00 | 1.20 |
| Healthy attempts per success | 1.00 | 1.00 |
| Final normal queue size | 0 | 0 |
| Final throttled queue size | 0 | 0 |

Final stored profile values:

| Username | Likes | Revision |
|---|---:|---:|
| healthy | 121,000 | 11 |
| limited | 121,000 | 11 |

During the corrected workload, the intermediate report showed:

- Healthy jobs had already started completing.
- The limited profile retained its previous value of 120,000 at revision 10.
- The latest limited-account error was `http_429`.
- The normal queue had 3 outstanding jobs.
- The throttled queue had 20 outstanding jobs.

The oldest outstanding queue-wait ages reported at that point were 7–8 seconds.

These results demonstrate that healthy work can progress independently while the limited account is cooling down, and that valid profile data remains available until a newer response is accepted.

The workload is intentionally small and local. It demonstrates behaviour under the selected scenario, not production-scale capacity.

## 5. Timeout relationship

Configured values:

| Setting | Value |
|---|---:|
| HTTP request timeout | 10 seconds |
| HTTP connect timeout | 3 seconds |
| Job timeout | 75 seconds |
| Horizon worker timeout | 80 seconds |
| Redis `retry_after` | 120 seconds |
| Overlap lock expiry | 90 seconds |

The job timeout is below the worker timeout. The worker timeout is below Redis `retry_after`, allowing the worker to be terminated before an unacknowledged reservation becomes available again.

The overlap lock expires after the worker timeout but before Redis redelivery.

These values should remain correctly ordered if any timeout is changed. The HTTP timeout should remain comfortably below the job timeout.

The job has a Laravel delivery-attempt ceiling of 20 because delayed releases count as queue attempts.

The domain retry limit is separately capped at five failed upstream attempts and a ten-minute window. This separates queue deliveries, including cooldown releases, from actual HTTP attempts.

## 6. Replay and crash-test limitations

The replay regression test invokes the same job handler a second time after its database transaction has committed.

It verifies that the completed-run guard:

- Prevents another upstream HTTP request.
- Preserves the stored profile.
- Preserves the revision.
- Preserves the successful-refresh timestamp.

This does not simulate killing a real Horizon worker or prove Redis reservation expiry and redelivery.

A stronger manual experiment would:

1. Add a temporary pause after the database commit.
2. Kill the worker process before it acknowledges the job.
3. Wait beyond `retry_after`.
4. Verify that Redis redelivers the job.
5. Confirm that the idempotency guard prevents another upstream request.

Fault injection should not remain in the submitted application path.

## 7. Scaling towards 50 million jobs per day

50 million jobs per day is approximately 579 jobs per second on average.

This average does not account for peak arrivals, bursts or job execution time.

Capacity planning requires measurements of:

- Peak and burst arrival rates per queue and account.
- Job duration distributions (p50/p95/p99).
- Queue wait, active concurrency and worker utilization.
- Retry amplification and attempts per accepted refresh.
- Upstream quotas, rate-limit scope, 429 frequency, provider latency and largest accounts.
- MySQL write throughput, query latency, lock waits, connection saturation, indexes and replication lag.
- Redis memory, command latency, queue depth, delayed and reserved jobs, and connection count.

Likely early bottlenecks include upstream quotas, provider latency and the database write path.

Potential improvements should be driven by measurements:

1. Determine whether the upstream provider offers a supported bulk endpoint.
2. Apply controlled per-account concurrency and fair queue partitioning.
3. Scale workers horizontally while respecting upstream rate limits.
4. Benchmark database write batching and partitioning.
5. Establish retention policies for `refresh_runs` and `refresh_attempts`.

The local workload does not demonstrate or guarantee capacity for 50 million jobs per day.

## 8. Production incident plan

### First 15 minutes

1. Check Horizon for queue age, queue depth, active workers, failed jobs and worker restarts. Compare normal and throttled queues.
2. Check upstream status-code and latency rates, request volume, and the actual response body and schema for an affected profile. Redact credentials and personal data.
3. Compare profile `likes`, `revision`, `last_success_at`, `last_attempt_at` and error history. Identify records changed to zero or regressed since the incident began.
4. Pause affected refresh scheduling or isolate the failing account/provider. Continue serving last-known-good database data and reject malformed responses.
5. Preserve a database backup or snapshot and collect representative logs and fixtures before making changes.

### Rollout

1. Deploy response validation and conditional revision writes.
2. Run migrations.
3. Restart Horizon gracefully using `php artisan horizon:terminate` under the process manager.
4. Canary a small set of profiles.
5. Verify accepted revisions and timestamps.
6. Increase traffic gradually.

The invalid-response guard should remain enabled throughout deployment.

### Rollback

Rollback application code if it causes sustained job failures, unexpected schema errors or materially worsens queue age.

Do not roll back to the known broken parser while it can overwrite valid likes values.

Instead:

- Pause scheduling.
- Preserve the database.
- Deploy a hotfix or feature flag that rejects unrecognized payloads until a safe parser is restored.

### Recovery verification

Confirm that:

- Normal accounts continue refreshing.
- Oldest waiting age declines.
- Retry amplification falls.
- `last_success_at` advances only when data is accepted.
- Revisions never decrease.
- Sampled profile data matches the authorized upstream source.
- No valid likes values have been replaced by defaults.

## 9. Known limitations

- No live OnlyFans provider is implemented. The assessment fixtures define the upstream contract.
- No production load test or memory benchmark has been run.
- The two queue lanes demonstrate isolation for the supplied two-account workload. Production requires account-to-rate-limit-scope mapping and fair dynamic dispatch.
- The replay test simulates duplicate handler invocation, not an actual process crash or Redis redelivery.
- Alert delivery and long-term data retention/partitioning are not implemented.
- `refresh_runs` and `refresh_attempts` require a retention policy at scale.

## 10. Test results

Record the final test-suite output before submission.

```text
PASS  Tests\Unit\ExampleTest
✓ that true is true                                                                           0.02s  

PASS  Tests\Feature\ExampleTest
✓ the application returns a successful response                                               2.63s  

PASS  Tests\Feature\ProfileRefreshTest
✓ reproduction broken handler erases likes and claims success                                 0.16s  
✓ broken handler marks http errors as successful with data set "429 rate limited"             0.05s  
✓ broken handler marks http errors as successful with data set "500 empty body"               0.05s  
✓ accepts both response formats and preserves complete payload                                0.09s  
✓ invalid or failed response preserves last valid profile with data set #0                    0.06s  
✓ invalid or failed response preserves last valid profile with data set #1                    0.07s  
✓ invalid or failed response preserves last valid profile with data set #2                    0.06s  
✓ invalid or failed response preserves last valid profile with data set "empty 200"           0.06s  
✓ invalid or failed response preserves last valid profile with data set "malformed j s o n"   0.06s  
✓ invalid or failed response preserves last valid profile with data set "missing likes"       0.06s  
✓ invalid or failed response preserves last valid profile with data set "missing nested like… 0.06s  
✓ invalid or failed response preserves last valid profile with data set "negative likes"      0.06s  
✓ invalid or failed response preserves last valid profile with data set "decimal likes"       0.06s  
✓ invalid or failed response preserves last valid profile with data set "nonnumeric likes"    0.06s  
✓ invalid or failed response preserves last valid profile with data set "missing revision"    0.06s  
✓ invalid or failed response preserves last valid profile with data set "string revision"     0.06s  
✓ explicit numeric zero is valid                                                              0.07s  
✓ replay after database write does not repeat completed run                                   0.08s  
✓ older response arriving last cannot overwrite newer revision                                0.09s  
✓ retries are limited and attempt history is recorded                                         0.06s  
✓ rate limit sets cooldown and subsequent delivery skips upstream                             0.06s  
✓ 429 honors numeric retry after header                                                       0.06s  
✓ 429 honors http date retry after header                                                     0.06s  
✓ fansapi response is mapped and stored                                                       0.06s  
✓ pending work is not scheduled twice                                                         0.05s  
✓ refresh interval uses strictly greater than 100000 with data set #0                         0.06s  
✓ refresh interval uses strictly greater than 100000 with data set #1                         0.06s  
✓ refresh interval uses strictly greater than 100000 with data set #2                         0.07s  
✓ horizon has separate normal and throttled worker pools                                      0.03s  

Tests:    31 passed (105 assertions)
Duration: 4.79s
```

A redacted log excerpt should also demonstrate:

- A 429 response and cooldown.
- Healthy-account completion during the cooldown.
- Limited-account recovery after the cooldown.

## 11. Time spent

Total time spent: Approximately 12 hours.