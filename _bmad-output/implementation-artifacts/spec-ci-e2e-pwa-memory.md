---
title: 'The CI e2e job no longer kills the PWA container at its memory cap'
type: 'ci'
created: '2026-12-26'
status: 'done'
---

# The CI e2e job no longer kills the PWA container at its memory cap

## Intent

Shard 2/2 of `PWA (E2E)` on `main` ended with the `pwa` container `OOMKilled` 2m21s after start, and every later test
failed on a missing element. That must not recur, and the next approach to the limit must be visible on a green run.

## What the memory is

Measured on a 4 CPU / 16 GB host, containerised `next dev` (Next 16.4.6), the suite through Caddy, two workers, a fresh
stack per run, the cgroup sampled every 100 ms. MiB; "peak" is the cgroup's own maximum, page cache included.

| Run | cap | peak | anon max | dirty max | routes | result |
|-----|-----|------|----------|-----------|--------|--------|
| shard 2, as it was | 4g | 4096 (at the cap) | 2920 | 620 | 47 | survived |
| shard 2, as it was | 8g | **4580**, at 141 s | 3000 | 916 | 47 | green |
| whole suite, as it was | 8g | **4999** | 3294 | 708 | 70 | 1 failed (a) |
| shard 2, disk cache off | 4g | 3568 | 3358 | 77 | 48 | green |
| whole suite, disk cache off | 8g | 3991 | 3774 | 87 | 69 | 1 failed (a) |
| shard 2, disk cache and source maps off | 6g | 3030 | 2900 | 39 | 47 | green |
| **shard 2, as shipped** | 6g | **3597** (59%) | 3407 | 88 | 47 | green |
| **shard 1, as shipped** | 6g | **2428** (40%) | 2257 | 87 | 31 | 1 failed (a) |
| whole suite, production build | 4g | 340 | 326 | 0 | | 10 failed (b) |

(a) `bank-account-evidence-real-api` reads a download's name as `download` in this container's Chromium. It fails the
same way on every variant here, the production build included, and passes in CI.
(b) That one plus the nine tests that need the dev tools; see the proposal below.

- **The kill is Turbopack's disk cache.** `turbopackFileSystemCacheForDev` is on by default and writes a snapshot every
  120 s: up to 600 MiB more anonymous memory while it serialises, and up to 900 MiB of dirty page cache, unreclaimable
  until it reaches the disk. The first snapshot fell at 141 s here; the CI container died 141 s after its start. A
  slower disk or a faster compile makes the spike taller, which is why the same tree passed an hour earlier. The cache
  it wrote was 2 GB, in a volume CI throws away.
- **Underneath, a steady cost per route**: about 1.2 GiB for the first, then some 40 MiB each. It holds flat while the
  suite revisits compiled routes, so it is not a leak per request; no run repeated the whole suite on one server.
- **Not the JavaScript heap**: at most 516 MiB. Next sets its limit to half the HOST's memory (8139 MiB under a 4g cap),
  so that limit never bites, but the heap is not what grows.
- **Source maps** are about 15% of it. The share of the two languages' catalogues was not isolated.

## Decisions

1. **The disk cache is off in CI** (`DEV_PWA_DISK_CACHE=0` → `TURBOPACK_DEV_DISK_CACHE` → `next.config.ts`) and stays on
   for development, where `pwa_next` survives a restart. It also makes `memory.peak` mean something: with it on, page
   cache fills any cap and the figure says nothing about demand. Discarded: `turbopackMemoryEviction: "full"`, which
   evicts after a snapshot and so keeps the spike; turning source maps off, which costs readable stacks in the logs.
2. **The CI cap is 6g** (`DEV_PWA_MEM_LIMIT`), for the two jobs that run the suite. With the cache off alone, shard 2
   sits at 87% of 4g. The other containers held about 330 MiB after a run, on a 16 GB host like the runner. Discarded: a bigger cap alone,
   where 8g holds today's 4580 but leaves the peak depending on the runner's disk; a bigger default for development.
3. **Every run reports the peak against the cap** (`pwa/scripts/e2e-memory-report.mjs`, an annotation and the job
   summary), warns above 80%, and fails naming the kill when `OOMKilled` is true. From 59%, the warning is about 30 more
   routes in one shard away. Discarded: failing at a threshold, which reds a suite that passed.
4. **The weekly burn-in gets the same, and its seed reaches its own stack.** `COMPOSE_PROJECT_NAME` was missing from its
   run step, so the user seed went to a project with no stack and global setup ended in a 401: the three newest
   scheduled runs all failed there within a minute, before the first test.
5. **`php.rector.dry-run` clears Rector's cache**, its own commit: a warm cache exits 0 where CI exits 2.

## Proposal: serve the suite from a production build

The right end state. Measured on this tree: `next build` 42 s, peak 1.4 GB; the server then holds 340 MiB for the whole
suite and does not grow with routes; and it is the build users get. 241 of 251 tests pass unchanged. What it needs:

- The nine others use `/dev-throw` and `/backoffice/dev-tools/**`, gated on `NODE_ENV !== "production"`, which the
  build inlines. Serving them needs a build flag that opens dev tools in a production build, read by
  `isDevToolsAvailable()` and `proxy.ts`, plus a gate that no production compose file or image can set it. One of the
  nine asserts the message only `next dev` shows and becomes the redaction test instead.
- An e2e image target and a compose overlay for CI, with the build shared by the two shards.
- About a dozen files, and it reopens a security boundary (dev tools never in production), so it is the owner's call.

## Acceptance criteria

| AC | Evidence |
|----|----------|
| The shard that died has margin | Final runs above: 59% and 40% of the cap |
| The peak is printed on every run, green included | `e2e-memory-report.test.ts` ("annotates a green run"); the CI job |
| A kill fails the job and is named | Same file ("names the memory kill"); a real kill at a 1300m cap, exit 1 |
| The approach to the limit is visible first | Same file ("warns above the warning share and not at it") |
| The cap's comment states the measured figure | `compose.dev.yaml`; `docs/claude-code-quickref.md` |
| No timeout or retry raised, no test skipped | The diff |

## Verification

On the final tree: `php.stan` 0; `php.unit` 0 (7640 tests); `php.quality` and `php.quality.dry-run` 2, whose single red
is `composer.check.missing-deps` (this container has no `apcu`; CI is its arbiter, and no PHP changed); PWA `vitest` 0
(4092), `lint`, `lint:graph`, `typecheck`, `format` 0. Not run: Behat (no `api/src` or feature changed) and the burn-in
job, which only its weekly schedule starts; at ten repeats it may not fit its 60 minutes.

## Where the review layers ran

#1444, read whole at `dcc39457` by the session directing the work, not by its author: no finding. The three parallel
layers did not run. This is a CI change outside any story, with no security, GDPR or audit surface.
