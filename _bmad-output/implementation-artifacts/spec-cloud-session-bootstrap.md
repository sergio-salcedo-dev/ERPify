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
| Without image, vendor, caches or volumes, `make cloud.bootstrap` exits 0 | cold run |
| The image is built from the committed Dockerfile and holds `apcu` and `xdebug` | `image_has_extensions` in the script |
| `composer.check.missing-deps` runs to a verdict | proof step of the script |
| The four live-stack probes pass | proof step of the script |
| Production, staging and CI never layer the overlay | `make ENV=prod docker.info`; the CI run |
| A constructor changed after the prod container was compiled does not red the gates | before/after on the merge of `origin/main` |
| The redaction gate cannot pass over a container of another tree | processor un-enrolled under a stale cache: green before, red after |

## Verification

The commands and their exit codes are in the PR body.

## Where the review layers ran

Pending.
