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

1. **gitleaks, not Semgrep, for secrets.** Semgrep already runs here and its `p/secrets` ruleset is free, but it reads
   files. gitleaks reads commit ranges, and a secret added and then removed is published all the same.
2. **A pull request is scanned twice, tree and commits; `main` by tree.** The tree catches what a merge commit brings in,
   which `git log -p` does not show; the commits catch what the tree no longer holds. Both are steps of the existing
   `static` job, whose later steps run whatever these answer: a job of its own bills a started minute for seconds, and
   `static` is the one job that runs on a dependabot pull request.
3. **Exceptions by whole value.** `generic-api-key` is excepted by value shape AND test path; the 31 hits on the tree were
   opened first (18 entity ids, 2 deliberately wrong tokens, 4 recovery codes, the RFC 6238 seed, a golden vector, a
   placeholder secret, 3 dummy Sentry tokens, a placeholder digest). The two local rules except committed placeholders by
   exact value. Discarded: a baseline, exempting the test paths whole, inline comments.
4. **Two local rules** (`.gitleaks.toml`): a secret assigned to an environment variable, recognised by the variable's
   name, and a password in a URL's userinfo. gitleaks missed `AUDIT_KEK` and most base64 values. Discarded: a list of our
   variables, which leaves the next one out; and any spelling of an assignment, which matched 150 constants and type
   names.
5. **The scan fails closed.** gitleaks exits 0 over the part of its input it could read, so each input is read once
   before it (`git log`, `tar`) and any error line it logs is a failure.
6. **What gitleaks skips by path is read again on stdin**, where there is no path: lock files, SVG, vendored trees and
   `.gitleaks.toml` itself. Its ruleset has no setting to turn that off, and a vendored copy of it would go stale.
7. **Trivy, as a digest-pinned image reading a saved tar.** Its ignore file has a reason and an expiry per entry, and an
   entry with no date fails the target. Its releases and its GitHub Action were compromised in March 2026
   (GHSA-69fq-xp46-6x23: images 0.69.4 to 0.69.6), so the Action is not used, and the container gets no docker socket,
   credential or capability. The pinned 0.77.0 was released on 2026-12-01; Docker Hub and GHCR serve the same digest.
8. **`image-scan.yml` stays outside `CI Status`.** It runs on pull requests that touch what the images are built from, and
   weekly. A CVE published overnight must not block an unrelated pull request. A red weekly run opens an issue, because
   GitHub mails a scheduled failure only to the last editor of the cron line.
9. **Built from scratch, and so is a documented deploy.** The scan is `--pull --no-cache`; a host reusing its layer cache
   could ship older packages than the ones scanned, so every runbook that deploys production runs `make docker.build`
   first. Discarded: scanning the cached build, whose age is the runner's and not the host's.
10. **The PWA's lock file is scanned beside its image**: a package bundled into a Next chunk leaves no record there.
11. **Pins live in `tools/supply-chain/compose.yaml`**, in dependabot's docker-compose lane; in a `.mk` nothing would watch
    them. An unused `restic_release` stage keeps the official image in its docker lane.

## What the first scan found, and the fix

| Finding | Fix |
|---|---|
| Debian base of 2026-11-23: 7 packages | digest bump, in `api/` and `renderer/` |
| npm's bundled `tar` in the PWA image: 22 | npm and npx removed from the `prod` stage, where nothing calls them |
| restic 0.20.0 built with Go 1.27.4 and x/net 0.62.0: 5 ids, no newer release | built from the signed release source with Go 1.27.5 and x/net 0.64.0 |

`go get` of x/net 0.64.0 also raised x/crypto and x/sys, its own minimums. No source change was needed.

`make php.ledger.integration` was already red with the official 0.20.0 binary: that release exits 1 on a corrupt snapshot
and 3 on a refused `forget`, where the test expected 0 from both. The adapter refuses the ledger either way. The test, the
class docblock and the runbook now state what 0.20.0 does.

`pwa/.gitignore` listed build directories one by one, so any other `NEXT_DIST_DIR` was committable; it and its three
sibling ignore lists now cover `.next*`.

## Acceptance criteria and their tests

Every value planted is random and lived only in throwaway clones; no run printed one. "Tree" is `make secrets.scan`, "range"
is `make secrets.scan.diff`.

| Planted | Tree | Range |
|---|---|---|
| Nothing | 0 | 0 |
| Provider token in a test file, with an inline `gitleaks:allow` | 2 | 2 |
| Token beside a `.gitleaksignore` | 2, refused | 2, refused |
| Token in a file marked `-diff`, or `binary`, in `.gitattributes` | 2 | 2 |
| Token after a NUL byte | 2 | 2 |
| Token in `.gitleaks.toml`, an SVG, a `package-lock.json`, a `node_modules` file | 2 each | 2 each |
| Token added and then removed | 0 | 2 |
| Token only in a merge commit | 2 | 0 |
| Token in a file starting with a PDF's first bytes | 0, §7 | 2 |
| Token in a UTF-16 file | 0, §7 | 0, §7 |
| Entity id outside the tests, random value inside them | 2 | 2 |
| Each secret variable of `.env.prod.example`, plus `DATABASE_URL`, `SENTRY_AUTH_TOKEN` and a ledger URL with a password | 2 each | 2 each |
| `AUDIT_KEK` as quoted YAML, shell export and compose default | 2, all three | 2, all three |
| A tracked file that cannot be read; a blob that cannot be read | 2 | 2 |

gitleaks alone exits 0 over that unreadable blob ("0 commits scanned"). With our first read of the log removed, its logged
error still fails the target.

| Image scan | Exit |
|---|---|
| Planted composer and npm packages (11 and 4 findings); the same base without them | 2; 0 |
| Production `lodash` 4.17.11 in a lock file; the same as a dev dependency; no such file | 1; 0; 1 |
| Missing image beside a clean one; unreachable database | 1; 1 |
| `SCAN_SERVICES=` empty; an unknown service | 2; 2 |
| Exception without `expired_at`; with it | 1; 0 |

| Also proved | How |
|---|---|
| restic keeps working | `restic version` prints 0.20.0 with go1.27.5; `make php.ledger.integration`: 0 |
| The unused `restic_release` stage is skipped | its image is not even resolved in the build log |
| The PWA image serves a page without npm | built here, `GET /login`: 200 |
| The renderer image is clean | built and scanned here: 0 |
| The three production images are clean | the pull request's own `image-scan.yml` run |

## Measured on the runner

| Job | Build | Scan | Total |
|---|---|---|---|
| php | 2 min 16 s (the restic stage: 58 s, in parallel with the PHP extensions' 95 s) | 16 s | 2 min 38 s |
| pwa | 1 min 13 s | 24 s | 1 min 42 s |

Five billed minutes a run for those two; the renderer's job came later and bills its own. The restic stage is also part of
the dev image, where CI's layer cache holds it.

## Residuals

`PRODUCTION_SECURITY_CHECKLIST.md` §7, *The supply-chain scans see less than "no secret, no vulnerability"*.

## Verification

`make php.unit` 0 (7829 tests, 19 skipped), `make php.behat` 0 (772 scenarios), `npx vitest run` 0, PWA lint, graph, typecheck
and format 0, `make shell.lint` 0, `make php.stan` 0, actionlint on both workflows 0. `make -k php.quality.dry-run`: red only on
`composer.check.missing-deps`, which needs `apcu` and is decided by CI.

## Where the review layers ran

All three (Blind Hunter, Edge Case Hunter, Acceptance Auditor) on the pull request at `2397ea09`, 2026-12-28, as one set of
19 findings, all applied. The ones that changed behaviour: a `.gitleaksignore`, a `.gitattributes` line or a NUL byte
switched the secret scan off; gitleaks passed over input it could not read; the key-encryption key and passwords in URLs
were not recognised; the renderer image and the packages bundled by Next were not scanned; a deploy reusing its layer cache
was not what the scan built; and nothing proposed restic releases any more. The fixes have had no second read.
