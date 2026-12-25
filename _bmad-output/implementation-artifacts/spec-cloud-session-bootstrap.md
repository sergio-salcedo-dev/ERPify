---
title: One command takes a cloud agent container to truthful local gates
status: in-review
branch: chore/cloud-session-bootstrap-rnaf
---

# Quick spec — cloud session bootstrap

## Intent

A cloud agent container could not build the PHP image, so every session used a hand-patched one without `apcu` and
`xdebug`; `composer.check.missing-deps` then failed before checking anything and hid an undeclared package. Measured
causes and the operator's view: `docs/runbooks/cloud-agent-session.md`.

## Decisions

- **A generated compose overlay outside every checkout**, layered on the dev stack by `make/config.mk` when present.
  Discarded: a second Dockerfile, a build argument in `api/Dockerfile`, a gitignored file inside each checkout.
- **The agent proxy for builds, the CA bundle for running containers.** Trusting the CA does not cure PEAR, which speaks
  HTTP/1.0 to a gateway that answers 426.
- **The gates that read the production container compile their own**, in a build directory per PHPUnit process
  (`CompiledProductionContainer`). Discarded: clearing the cache at bootstrap or in `db.test.prepare`, which leaves the
  gate judging another tree whenever it is run any other way.
- **`php.lint.prod-container` removes `var/cache/prod`** instead of `cache:clear`, which boots the stale container first.
- **No `SessionStart` hook**: proposed to the owner in the PR body.

## Acceptance criteria and their proof

| AC | Proof |
|----|-------|
| Without image tag, vendor, caches or volumes, `make cloud.bootstrap` exits 0 | run with the Docker layer cache present; from an empty Docker it is unproven |
| The image is built from the committed Dockerfile and holds `apcu` and `xdebug` | `make cloud.image.build` (`docker compose … build php`), then `php -m` inside the image |
| `composer.check.missing-deps` runs to a verdict | proof step of the script |
| The four live-stack probes pass | proof step of the script |
| Production, staging and CI never layer the overlay | `make ENV=prod docker.info`; the CI run |
| A constructor changed after the prod container was compiled does not red the gates | before/after on the merge of `origin/main` |
| The redaction gate cannot pass over a container of another tree | processor un-enrolled under a stale cache: green before, red after |

## Verification

| Check | Exit |
|---|---|
| `make cloud.bootstrap` end to end, image rebuilt without cache (base images present), proofs included | 0, 7 min 52 s |
| `composer.check.missing-deps`; the four live-stack probes | passed; 11 tests OK |
| Cold run of the first version: no image tag, vendor, caches or volumes, layer cache present | 0, 2 min 31 s |
| Daemon branch with stub binaries: starts with the mirror, exits at once, hangs, foreign proxy, no mirror | each reported as designed |
| `make cloud.bootstrap c='--no-verify'` over a planted stale worker container; plain `up --wait` over it | 0; 2 |
| `php.lint.prod-container` and the three production-container gates over the cache a real merge left stale | red before, green after |
| Redaction processor un-enrolled under a stale cache | green before, red after |
| `make shell.lint` | 0 |
| `make -k php.quality.dry-run` | 0 |
| whole `make php.unit` | 0, 7292 tests |

## Where the review layers ran

Blind Hunter, Edge Case Hunter and Acceptance Auditor, 2026-12-25, at `f74f463b`: no GRAVE, one MAJOR (an empty Docker was
unproven and its known failure, Docker Hub's 429, unhandled). Every patch was applied except one part: the child kernel
gets no private `APP_CACHE_DIR`, because `Erpify\Kernel::getCacheDir()` does not read it and only translation catalogues
land there.
