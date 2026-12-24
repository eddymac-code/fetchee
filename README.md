# Fetchee — Resilient Profile Refresh Service

Laravel 13 / PHP 8.3+, MySQL, Redis, Horizon and Laravel Scout.

Fetchee is a profile data-ingestion service designed to fetch upstream profile data, validate responses, preserve the last known-good data, and process refreshes asynchronously.

## Provider scope

The assessment workload and regression tests use the deterministic fake upstream.

FansAPI is an optional third-party provider integration.

OnlyFans does not publish a general-purpose public developer API. This project does not reverse-engineer private OnlyFans endpoints, automate login, or require Apify.

Fans API documents a public-profile endpoint (`GET /api/profiles/{username}`) on its own service. This is a third-party provider API, not a direct OnlyFans API.

The documented public-profile endpoint does not guarantee a monotonically increasing upstream `revision`, which is required by the assessment's revision-protected writer. A local timestamp is not treated as an upstream revision.

Therefore, the fake provider is the authoritative source for testing revision ordering.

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

## 3. Setup and installation

### Requirements

Ensure the following are installed and running:

- PHP 8.3 or later.
- Composer.
- MySQL.
- Redis.
- Node.js and npm (for frontend dependencies, if required).

### 3.1 Extract and install dependencies

Extract the submitted ZIP, open a terminal in the project directory and run:

```bash
cd fetchee

composer install
npm ci
```

`npm ci` uses the versions recorded in `package-lock.json`. If the project does not require frontend asset compilation, installing Node dependencies is optional.

### 3.2 Configure the environment

Copy the example environment file:

```bash
cp .env.example .env
```

Generate the application key:

```bash
php artisan key:generate
```

Open `.env` and configure the local environment.

At minimum, check the following settings:

```env
APP_ENV=local
APP_DEBUG=true
APP_URL=http://localhost:8000

DB_CONNECTION=mysql
DB_HOST=127.0.0.1
DB_PORT=3307
DB_DATABASE=fetchee
DB_USERNAME=root
DB_PASSWORD=

QUEUE_CONNECTION=redis
CACHE_STORE=redis

REDIS_CLIENT=predis
REDIS_HOST=127.0.0.1
REDIS_PASSWORD=null
REDIS_PORT=6379

SCOUT_DRIVER=database
PROFILE_SOURCE=fake
```

Adjust the database credentials, port and Redis settings to match your local installation.

Keep `PROFILE_SOURCE=fake` for the assessment workload and automated tests. No external provider account or API key is required for the default setup.

### 3.3 Create the databases

Create the application and test databases:

```sql
CREATE DATABASE fetchee CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE DATABASE fetchee_test CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
```

Run the application migrations:

```bash
php artisan migrate
```

### 3.4 Run the tests

The test environment is configured through `phpunit.xml` to use the separate `fetchee_test` database.

Verify that its database connection settings are correct before running:

```bash
php artisan test
```

The test suite uses Laravel's database testing facilities to prepare the required schema.

If you prefer to migrate the testing database separately, configure a dedicated `.env.testing` with the test database credentials, then run:

```bash
php artisan migrate --env=testing
```

Do not point the testing environment at the development database.

### 3.5 Start the application and queue workers

Start the Laravel development server:

```bash
php artisan serve
```

In another terminal, start Horizon:

```bash
php artisan horizon
```

Optionally, start the scheduler in a third terminal:

```bash
php artisan schedule:work
```

Horizon is available at:

```text
http://localhost:8000/horizon
```

It provides visibility into the configured supervisors, queues and job processing.

If you change environment configuration while Horizon is running, restart the workers so they load the updated configuration.

### 3.6 Optional: Test live profile retrieval through FansAPI

Fetchee includes an optional integration with FansAPI, a third-party public-profile data provider. This is separate from the deterministic fake upstream used by the assessment workload.

To test it:

1. Create an account and API key through the [FansAPI dashboard](https://app.onlyfansapi.com/api-keys).
2. Update `.env`:

```env
PROFILE_SOURCE=fansapi
FANSAPI_KEY=your_api_key
PROFILE_HTTP_TIMEOUT=30
```

3. Clear cached configuration:

```bash
php artisan config:clear
```

4. Restart Horizon so the workers load the updated environment.

5. Open Tinker:

```bash
php artisan tinker
```

6. Make the test profile eligible for refresh:

```php
App\Models\Profile::where('username', 'madison420ivy')
    ->update([
        'next_refresh_at' => null,
        'pending_until' => null,
    ]);
```

7. Schedule the refresh:

```bash
php artisan profiles:schedule madison420ivy
```

8. Inspect the result:

```bash
php artisan profiles:report
```

Compare the stored likes count with the corresponding public profile.

The provider may return cached data. Its response does not include the monotonically increasing upstream revision required by the assessment, so the integration uses a locally observed timestamp for ordering rather than claiming an upstream revision.

**Important:** Keep the API key in `.env`. Do not commit it or include it in the submitted ZIP.

After testing live retrieval, restore the deterministic fake source:

```env
PROFILE_SOURCE=fake
```

Then clear configuration and restart Horizon again before running the assessment workload.

### 3.7 Reproduce the assessment workload

With Redis and Horizon running, execute the broken-handler scenario:

```bash
php artisan profiles:workload --broken
php artisan profiles:report
```

Then run the corrected implementation:

```bash
php artisan profiles:workload
php artisan profiles:report
```

The default workload dispatches 20 jobs for the rate-limited account and 5 for the healthy account.

Run the report during the cooldown and again after it expires to observe queue isolation, retry behaviour and recovery.

For additional workload details and expected results, see the sections below.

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

The job uses retryUntil() to bound queue deliveries to a ten-minute window. Delayed releases, including cooldown releases, may consume queue deliveries without making another upstream request. Separately, the domain retry policy limits actual failed upstream attempts to five.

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
✓ that true is true                                                                           0.01s  

PASS  Tests\Feature\ExampleTest
✓ the application returns a successful response                                               1.85s  

PASS  Tests\Feature\ProfileRefreshTest
✓ reproduction broken handler erases likes and claims success                                 0.06s  
✓ broken handler marks http errors as successful with data set "429 rate limited"             0.02s  
✓ broken handler marks http errors as successful with data set "500 empty body"               0.02s  
✓ accepts both response formats and preserves complete payload                                0.04s  
✓ invalid or failed response preserves last valid profile with data set #0                    0.04s  
✓ invalid or failed response preserves last valid profile with data set #1                    0.03s  
✓ invalid or failed response preserves last valid profile with data set #2                    0.03s  
✓ invalid or failed response preserves last valid profile with data set "empty 200"           0.03s  
✓ invalid or failed response preserves last valid profile with data set "malformed j s o n"   0.03s  
✓ invalid or failed response preserves last valid profile with data set "missing likes"       0.03s  
✓ invalid or failed response preserves last valid profile with data set "missing nested like… 0.03s  
✓ invalid or failed response preserves last valid profile with data set "negative likes"      0.03s  
✓ invalid or failed response preserves last valid profile with data set "decimal likes"       0.03s  
✓ invalid or failed response preserves last valid profile with data set "nonnumeric likes"    0.03s  
✓ invalid or failed response preserves last valid profile with data set "missing revision"    0.03s  
✓ invalid or failed response preserves last valid profile with data set "string revision"     0.03s  
✓ explicit numeric zero is valid                                                              0.03s  
✓ replay after database write does not repeat completed run                                   0.04s  
✓ older response arriving last cannot overwrite newer revision                                0.05s  
✓ retries are limited and attempt history is recorded                                         0.03s  
✓ rate limit sets cooldown and subsequent delivery skips upstream                             0.03s  
✓ 429 honors numeric retry after header                                                       0.03s  
✓ 429 honors http date retry after header                                                     0.03s  
✓ fansapi response is mapped and stored                                                       0.03s  
✓ pending work is not scheduled twice                                                         0.02s  
✓ rate limited job moves from normal to throttled queue                                       0.03s  
✓ refresh interval uses strictly greater than 100000 with data set #0                         0.03s  
✓ refresh interval uses strictly greater than 100000 with data set #1                         0.03s  
✓ refresh interval uses strictly greater than 100000 with data set #2                         0.03s  
✓ horizon has separate normal and throttled worker pools                                      0.01s  

Tests:    32 passed (109 assertions)
Duration: 2.89s
```

## 11. Time spent

Total time spent: Approximately 12 hours.

## Unfinished Work and Engineering Trade-offs

The implementation focuses on the assessment's highest-priority requirements: retrieving and validating profile data, protecting previously accepted data, and demonstrating recovery from upstream failures.

The following work remains incomplete:

### 1. Atomic queue dispatch

When an account receives a rate limit response, the implementation updates the refresh run's queue metadata and dispatches a replacement job to the throttled queue.

These operations are not atomic. If the application process terminates after the database update but before the replacement job is published, the run could remain marked as queued without an actual job in Redis.

A production implementation should use a transactional outbox. The database transaction would persist both the state change and a dispatch intent. A separate publisher would deliver pending intents to Redis, with retries and duplicate-safe processing.

This was identified but not implemented within the assessment.

### 2. Real worker-crash and Redis-redelivery testing

The replay test invokes the handler again after its database work has committed. It verifies the completed-run guard but does not simulate terminating a Horizon worker before acknowledgement or waiting for Redis reservation expiry.

A process-level fault-injection test remains outstanding.

### 3. Dynamic rate-limit classification and fair scheduling

The current implementation uses two fixed queue lanes. This demonstrates isolation for the supplied healthy and rate-limited accounts, but it does not dynamically redistribute already-queued jobs when an account becomes rate-limited.

A production implementation would need to classify work according to the provider's actual rate-limit scope and use dynamic routing, partitioning or a fair dispatcher.

### 4. Production-scale validation

The local workload demonstrates the intended behaviour but does not establish capacity for 50 million jobs per day.

Load testing, memory profiling, database throughput benchmarking, Redis capacity testing and production alert delivery remain outstanding.

### Why the above areas were not prioritised

The assessment allocates 70% of its marks to profile data retrieval. I therefore prioritised response parsing, validation, preservation of last-known-good data, revision protection and regression coverage.

The next priority was queue recovery and account isolation: bounded retries, cooldown handling, overlapping-job protection and the separate Horizon worker pools.

Observability and scaling were addressed through structured logs, workload reporting, timeout configuration, operational guidance and capacity-planning considerations.

The transactional outbox, process-level crash testing and production-scale benchmarking were identified as further engineering work rather than implemented without sufficient time to validate them properly.