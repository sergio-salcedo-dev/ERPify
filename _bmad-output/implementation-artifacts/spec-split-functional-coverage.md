---
title: 'CI runs PHPUnit in shards with room under the job limit'
type: 'ci'
created: '2026-12-30'
status: 'in-review'
---

# CI runs PHPUnit in shards with room under the job limit

## Intent

`API Coverage (PHPUnit, functional)` took 10.2 and 14.2 minutes on the same code, against a limit of 15. Split the slow
PHPUnit jobs so that the slowest shard has clear room and the run does not get longer. Every test runs in exactly one
shard, and a new test directory cannot fall out of all of them.

## Measured (25 successful runs, 2026-12-29 and 30, minutes)

| Job | min | median | max |
|---|---|---|---|
| API Coverage (functional) | 7.3 | 10.0 | 14.2 |
| API Tests (PHPUnit) | 7.2 | 10.9 | 13.1 |
| API Lint | 5.8 | 7.4 | 9.0 |
| PWA (Node) | 4.2 | 5.1 | 7.8 |
| PWA (E2E), slower shard | 4.6 | 5.9 | 7.2 |
| API Coverage (rest) | 3.3 | 4.2 | 5.1 |
| API Behat | 2.9 | 4.1 | 4.8 |
| API Coverage (documents) | 2.9 | 3.7 | 4.3 |
| API Build | 0.5 | 1.1 | 1.4 |

In the last 15 of them one of the first two jobs always finished last, so splitting only one moves nothing. The whole run
took 13.4 to 18.9 minutes and no job waited more than 35 seconds for a runner.

Time of the suite by directory, one local strict run (637 s): `Functional/Gate` 161, `Functional/Iam` 125,
`Functional/Shared` 99, `Functional/Documents` 96, `Functional/Backoffice` 70, `Unit` 66, `Functional/Organization` 19.

A functional coverage job cancelled at the limit (run 52697616895) was slow, not stuck: its log shows all 2031 tests done
in 13:26 and the cancellation during the report. About 5.7 of those minutes went to `Functional/Gate`, the heaviest
directory under coverage. On a runner that slow its own shard takes about 7.5 minutes with setup.

## Decisions

1. **More test suites in `phpunit.dist.xml`, as `documents` already was.** `gate` and `iam` leave `functional`, which
   keeps every directory no other suite names. PHPUnit 13.5 has no `--shard`. Discarded: a script that spreads files by
   hash or by recorded time. It balances better, but adds a program to maintain and moves tests between jobs.
2. **Coverage runs one job for each suite (5), the strict run two groups of suites.** Every shard pays about 1.5
   minutes of setup, and below about 7 minutes API Lint is the longest job. Discarded: five strict shards.
3. **The page-renderer step runs on `strategy.job-index == 0`.** Discarded: naming a suite in the condition, which
   would skip the step without a word when the suite is renamed; a job of its own, which pays the setup for 35 seconds.
4. **One gate, run by the lint job.** The remainder suites cover a new directory by construction. What construction does
   not cover is an exclusion without its suite, and a suite missing from a matrix or from SonarCloud's list.
5. **`CI Status` is unchanged.** The result of a matrix job is the result of all its shards.
6. **The limit stays at 15.**

## Acceptance criteria and tests

| Criterion | Evidence |
|---|---|
| Every test runs in exactly one shard | test ids of the five suites, and of the two strict shards, equal the whole run's |
| A new directory is run | a test planted in `tests/Functional/Zzz` and in `tests/Zzz` was listed by `functional` and `rest` |
| A partial split fails | `PhpunitShardPartitionGateTest`, seen red for each case under Verification |
| SonarCloud receives every report | same gate, and the download step of the PR's run |
| `CI Status` needs every shard | `needs: [api-test, api-coverage]`, both matrix jobs |

## Verification

The gate went red (exit 2) on: a directory excluded with no suite; a suite still inside the remainder; an exclusion naming
no directory; a suite missing from the coverage matrix, missing from the strict matrix, or twice in it; an `exclude` in a
matrix; a report missing from SonarCloud's list.

Checks and exit codes: in the pull request.

## Where the review layers ran

Pending.
