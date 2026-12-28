---
title: 'CI scans for committed secrets and for vulnerable production images'
type: 'ci'
created: '2026-12-28'
status: 'in-review'
---

# CI scans for committed secrets and for vulnerable production images

## Intent

The scan half of Phase A of `docs/saas-production-roadmap.md`. A secret committed to the repository and a fixable
HIGH/CRITICAL vulnerability in what a deploy runs must each turn a check red. Publishing images, a registry, signing and
SBOM publication are out of scope.

## Decisions

1. **gitleaks, not Semgrep, for secrets.** The Semgrep here runs three local taint rules; its secrets ruleset is a paid
   product and writing one would be ours to maintain. gitleaks brings provider rules and reads git ranges.
2. **A PR is scanned by commit, `main` by tree.** The net diff would miss a secret added and then removed, which the push
   published all the same. It is a step of the existing `static` job: a job of its own bills a started minute for
   seconds, and `static` is the one job that runs on a dependabot PR.
3. **One rule excepted, by value shape AND test path** (`.gitleaks.toml`). All 31 hits of `generic-api-key` on the tree
   were opened first: 18 entity ids, 2 deliberately wrong tokens, 4 recovery codes, the RFC 6238 seed, a golden vector,
   a placeholder secret, 3 dummy Sentry tokens and a placeholder digest. Discarded: a baseline, exempting the test paths
   whole, inline comments (both targets ignore them).
4. **Trivy, as a digest-pinned image reading a saved tar.** Its ignore file has a reason and an expiry per entry, which
   Grype's lacks. Its releases and its GitHub Action were compromised in March 2026 (GHSA-69fq-xp46-6x23: images 0.69.4 to
   0.69.6), so the Action is not used, and the container gets no docker socket, credential or capability. The pinned
   0.77.0 was released on 2026-12-01; Docker Hub and GHCR serve the same digest.
5. **`image-scan.yml` stays outside `CI Status`.** It runs on PRs that touch the Dockerfiles, the locks or the scan, and
   weekly. A CVE published overnight must not block an unrelated PR. A red weekly run opens an issue, because GitHub
   mails a scheduled failure only to the last editor of the cron line.
6. **Built as a deploy builds, without cache.** `compose.prod.yaml` with the template env file. A cached apt layer would
   be scanned at the age of the cache.
7. **Pins live in `tools/supply-chain/compose.yaml`**, added to dependabot's docker-compose lane; in a `.mk` nothing
   would watch them.

## What the first scan found, and the fix

| Finding | Fix |
|---|---|
| Debian base of 2026-11-23: 7 packages | digest bump, in `api/` and `renderer/` |
| npm's bundled `tar` in the PWA image: 22 | npm and npx removed from the `prod` stage, where nothing calls them |
| restic 0.20.0 built with Go 1.27.4 and x/net 0.62.0: 5 ids, no newer release | built from the signed release source with Go 1.27.5 and x/net 0.64.0 |

`go get` of x/net 0.64.0 also raised x/crypto and x/sys, its own minimums. No source change was needed.

`make php.ledger.integration` was already red with the official 0.20.0 binary: that release exits 1 on a corrupt snapshot
where the test expected the older skip-and-exit-0. The adapter refuses the ledger either way. The test, the class
docblock and the runbook now state what 0.20.0 does.

`pwa/.gitignore` listed build directories one by one, so any other `NEXT_DIST_DIR` was committable; it and its three
sibling ignore lists now cover `.next*`.

## Acceptance criteria and their tests

| AC | Proof |
|---|---|
| A provider token in a test file is red, inline `gitleaks:allow` or not | planted fake in a scratch clone, `make secrets.scan`: exit 2, value not printed |
| A secret added and then removed is red on the range | same clone, `make secrets.scan.diff`: exit 2 |
| An entity id outside the tests, and a random value inside them, are red | same clone, both targets: exit 2, two findings |
| An unreadable range, an empty stream | exit 2 and exit 1, never a clean verdict |
| Today's tree is clean | `make secrets.scan`: exit 0 |
| A vulnerable composer or npm package is red | planted image, `make images.scan`: exit 2, 11 and 4 findings; the same base without them: exit 0 |
| One vulnerable image of two, a missing image, an unreachable database | exit 2 each |
| restic keeps working | `restic version` prints 0.20.0 with go1.27.5; `make php.ledger.integration`: exit 0 |
| The PWA image serves a page without npm | built here, `GET /login`: 200 |
| Both production images are clean | the `image-scan.yml` run on the pull request: both jobs green, 0 findings in the Debian packages, `installed.json`, the FrankenPHP and restic binaries and the PWA's packages |

## Measured on the runner

| Job | Build | Scan | Total |
|---|---|---|---|
| php | 2 min 16 s (the restic stage: 58 s, in parallel with the PHP extensions' 95 s) | 16 s | 2 min 38 s |
| pwa | 1 min 13 s | 24 s | 1 min 42 s |

Five billed minutes a run. The restic stage is also part of the dev image, where CI's layer cache holds it.

## Verification

`make php.unit` 0, `make php.behat` 0, `npx vitest run` 0, PWA lint, graph, typecheck and format 0. `make -k php.quality`
and `make -k php.quality.dry-run`: red only on `composer.check.missing-deps`, which needs `apcu` and is decided by CI.

## Residuals

`PRODUCTION_SECURITY_CHECKLIST.md` §7, *The supply-chain scans see less than "no secret, no vulnerability"*.

## Where the review layers ran

Pending.
