# ERPify ↔ ERPifAI convergence roadmap

> **Status:** proposal — **nothing here is decided except what is marked "decided"**. Persistence strategy and aggregate boundaries are the owner's call (root `CLAUDE.md` → *Architecture*): every phase that touches them opens with the options and their cost, and waits. · **Date:** 2026-12-07 · **Owner:** Sergio

## Why

ERPify (this repo, PHP 8.5 / Symfony 8 API + Next.js PWA) and its sister project ERPifAI (a private TypeScript monorepo, DDD + hexagonal, Postgres per context) are two languages for one organization. They grow side by side: each takes the other's best idea, neither copies blindly. This page is the ERPify side of that exchange: what ERPify improves, in phases, with a ready-to-use prompt per phase.

**Decided (2026-12-07, owner):** the front end and the API stay separate deployables (the owner accepts that cost: two deployments, one contract to keep in sync). The PWA is already TypeScript/Next.js, so the ERPifAI side can reuse it almost as is; only the API changes language there.

## Points to improve (verified against `main` on 2026-12-07)

| # | Finding | Evidence |
| - | ------- | -------- |
| 1 | Timestamps are stored `TIMESTAMP(0) WITHOUT TIME ZONE`: the instant is ambiguous the moment two clocks or time zones meet. | `api/migrations/2026/Version20260828102209.php` and others |
| 2 | One membership per user and roles on the identity aggregate (`identity_user.roles`): deliberate and documented, but it cannot express «administrator of organization A, reader of B». | `Membership` docblock, `docs/adr/authorization-model-boundaries.md` |
| 3 | The Settings and Features pages are «planned module» placeholders: there is no model of where a setting lives or who owns it. | `pwa/src/app/backoffice` |
| 4 | The API contract is not generated into the PWA types, so the two sides can drift silently (the price of separate deployables). | verified in phase 0: no OpenAPI document existed, and every adapter restated its wire shapes by hand — closed for the four typed bank operations (search, get, create, update), the user preferences and the organization reads, open for every other adapter ([`adr/api-contract-openapi.md`](adr/api-contract-openapi.md)) |

## Phases

Each phase is one branch, one PR (repo rule), carrying tests, docs and migration. Each ends green on `make php.quality` / `make pwa.quality`.

| Phase | Goal | Gate to start |
| ----- | ---- | ------------- |
| 0 | Contract: generate the PWA's API types from the API's OpenAPI document and fail CI on drift. **Done (2026-12-24):** `api/openapi.json` generated from the code, PWA types generated from it, both gated in CI; what the generator cannot derive is listed in `api/.openapi-untyped-operations`; the bank, user preferences and organization adapters compile against the generated types. | none (no persistence change) |
| 1 | Time: `timestamptz` everywhere, UTC at the edge, one clock port. | **owner picks** between a big-bang migration and a per-table one, after seeing the cost of each |
| 2 | Authority: reopen `authorization-model-boundaries` deliberately — several memberships per user, roles per membership, scope list normalised (rows, not a text array). | **owner decides the aggregate boundary** (options A and B below) |
| 3 | Settings: a real Settings capability — each context owns its settings, a company profile owns identity and legal data, **draft and publish are separate actions**, and the page shows the published state, not only the saved one. | phase 2 decided |
| 4 | Reuse: write down which PWA parts are framework-neutral (components, hooks, boundary rules) so the TypeScript sister can adopt them. | phase 0 done |

Phase 2 options: **A** one role per membership plus a list of legal entities in scope (today's behaviour, normalised); **B** a different role per legal entity (more power, more complex permission queries). Recommendation: **A**, B can be added later without touching what works.

What ERPify may take back from ERPifAI, each as its own finding when a phase touches the area: application-assigned UUID v7 ids, `CHECK` constraints for closed lists, normalised scope rows, seeds read from a file kept outside the repo, a published/draft gate for anything legal.

## Prompt (copy per phase; replace `<N>`)

```text
You work in ERPify (read CLAUDE.md, api/CLAUDE.md, pwa/CLAUDE.md first). Task: phase <N> of
docs/erpifai-convergence-roadmap.md.
1. Work in a worktree (make worktree.create); never on main; never merge.
2. Read the phase's gate. If it names an owner decision, STOP after presenting the options and
   their cost; do not model the aggregate or pick the persistence strategy yourself.
3. Smallest change that solves the phase (YAGNI); tests first (TDD); Boy Scout rule only inside
   the files you touch. Keep the hexagonal layering and the per-aggregate persistence rules.
4. Run the required checks (php.stan on changed files, php.quality, pwa.quality, deptrac).
5. Update the docs in the same PR (ADR in English, index.md line, this roadmap's status).
6. One PR, opened ready; the body says what is and is not done. Findings are commits, not new PRs.
```

## Out of scope

Copying ERPify's PHP into the TypeScript project: ideas travel, code does not. Merging the two repositories. Any change to production.
