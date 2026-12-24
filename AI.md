# AI Use and Verification Disclosure

## Tools used

- **Claude:** Assisted with the initial Laravel scaffold, implementation, tests and documentation. It also suggested Apify as a potential data source.
- **ChatGPT (GPT-6):** Assisted with reviewing the assignment requirements and project implementation, identifying configuration and reliability gaps, refining implementation decisions, reviewing test coverage and preparing documentation.
- **Laravel and package documentation:** Used as implementation references where applicable.

AI-generated suggestions and code were reviewed and adapted during development. The final implementation and verification decisions remain the developer's responsibility.

## What was reviewed and implemented

The development process included reviewing and refining:

- Environment configuration, queue connections, Redis settings and Horizon worker pools.
- HTTP response handling, payload normalization and validation.
- Revision-protected database writes and preservation of last-known-good data.
- Refresh attempt tracking, retry classification, exponential backoff and `Retry-After` handling.
- Account-scoped cooldowns and overlapping-job protection.
- Scheduler leases and duplicate scheduling prevention.
- Regression tests for response formats, invalid payloads, HTTP failures, duplicate delivery and out-of-order revisions.
- Queue isolation and workload reporting.

## Data provider decisions

The initial AI-assisted approach suggested using an Apify OnlyFans scraper. This was not adopted.

The assessment uses a deterministic local fake upstream as its primary test source. An optional FansAPI integration was also implemented and tested against the provider's public-profile endpoint.

FansAPI is a third-party service, not a direct OnlyFans API. Its response provides `favoritedCount`, which is mapped to the application's likes field. It does not provide the monotonically increasing upstream revision required by the assessment's revision-protected writer.

A locally observed timestamp is therefore used as an ordering value for this optional provider and is marked `revision_source: observed_at`. It must not be interpreted as a provider-guaranteed revision.

## Verification performed

The developer performed the following verification locally:

- Ran the application against a local MySQL database.
- Executed the full automated test suite successfully: **32 tests passed, with 109 assertions**.
- Tested the optional FansAPI integration using a registered account and API key.
- Successfully retrieved a live public profile and stored its likes count, which was compared against the corresponding public profile.
- Ran the deterministic workload to demonstrate the broken-handler behaviour, corrected data handling, rate-limit recovery and healthy-account progress.
- Tested the normal-to-throttled queue transition and the separate Horizon worker-pool configuration.

The live provider test establishes that the integration worked for the tested profile and request. It does not establish provider availability, accuracy or freshness for all profiles or future requests.

## Known limitations and unverified areas

- No direct OnlyFans API integration is implemented.
- FansAPI is an optional third-party integration and does not supply the upstream revision guarantee required by the assessment.
- The local workload is a behavioural demonstration, not a production capacity benchmark.
- The replay test invokes the handler again after database commit; it does not simulate an actual Horizon worker termination and Redis redelivery.
- Queue metadata updates and replacement-job dispatch are not atomic. A transactional outbox would address this reliability gap but was not implemented.
- Dynamic rate-limit classification and fair scheduling across large numbers of accounts remain future work.
- No production memory, concurrency or 50-million-jobs-per-day benchmark has been performed.
- Production alert delivery and long-term retention policies for refresh history have not been implemented.

## Responsibility and verification

AI tools assisted with implementation, review and documentation. They did not independently execute the final application against the developer's local services.

The developer performed the local execution, testing and live provider verification described above and is responsible for the submitted code and its documented limitations.