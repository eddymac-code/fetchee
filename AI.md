# AI use and verification disclosure

## Tools used

- Claude: assisted with the initial Laravel scaffold, initial implementation, tests and documentation; suggested an Apify actor as a data source.
- ChatGPT (GPT-6): reviewed the supplied project archive and the assignment requirements, identified configuration and reliability gaps, and assisted with the consolidated changes in this revision.
- Laravel documentation and package documentation were used as implementation references where applicable.

## What was checked during this revision

- Compared the actual environment values supplied by the developer with `.env.example` and Horizon configuration.
- Reviewed the queue connection, Redis queue names, worker timeout/retry-after relationship and cache-backed overlap/cooldown locks.
- Reviewed response normalization, validation, revision-conditional writes, attempt tracking, retry classification and scheduler leases.
- Added deterministic local fixtures and regression coverage for the specified response formats, invalid responses, failed HTTP responses, duplicate delivery and out-of-order revisions.

## Incorrect or questionable suggestion caught

The initial AI-assisted approach suggested an Apify OnlyFans scraper. This was rejected for the assessment because it adds a paid dependency, was not live-verified, and did not provide the required upstream revision. A locally generated request timestamp is not equivalent to an upstream data revision. The revised implementation uses deterministic fixtures and does not require an Apify token.

## Not verified

- This revision has not been run against the developer's local MySQL/Redis services in this execution environment.
- The environment available for this code review had PHP but no PDO database drivers, so database-backed PHPUnit execution and migrations could not be run here.
- No live OnlyFans API integration is claimed or implemented.
- No real Horizon worker kill/redelivery experiment has been performed.
- No production memory, concurrency or 50-million-jobs/day benchmark has been performed.

The developer must run migrations and tests locally, inspect Horizon, collect workload measurements, and update the README evidence table before submission.
