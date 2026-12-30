---
title: 'mt-15: Closure, nothing is isolated later'
type: 'chore'
created: '2026-12-30'
status: 'in-review'
baseline_commit: 'c03f5b58'
route: 'dispatch'
context:
  - '{project-root}/_bmad-output/specs/spec-multi-tenancy/SPEC.md'
  - '{project-root}/_bmad-output/specs/spec-multi-tenancy/story-plan.md'
  - '{project-root}/docs/adr/tenancy-model.md'
---

## Intent

Every business row is isolated and nothing is owed. This story takes away the means of owing: from here on a table, a route, a
command, a handler, a schedule or a limiter is isolated in the change that adds it. It also classifies what no policy reaches and
says in the roadmaps what is delivered and what is not.

It does not wait for mt-16 and mt-17, which wait for the owner's answer to OQ-9 and on whether they are postponed. Nobody has
answered. The folder stays open.

## Decisions

Of the director under the owner's delegation, 2026-12-30. The record is ADR `tenancy-model.md` D12 and D24.

1. **The shared parser refuses the words** `unscoped`, `until`, `no policy` and `mt-<n>` in any line of a registry, and says where the
   recipe is. Discarded: dropping them from the grammar alone, because a note of an `identity` or `platform` line is free text and
   they would pass as one; and a check in each gate, because provisioning reads the files too and would not have it.
2. **Provisioning keeps its proof.** `RegistryIsolationDebts` loses the branch that looked for marks, which the parser answers now, and
   keeps the rest: unknown verdicts, the tables, their policies, the role, the migrations and the trigger.
3. **The marks' helpers go**: `isOwed()`, `owesSomething()`, `owedToNobody()`, the settled copies of the registries. The tests of
   provisioning run over the files that ship.
4. **One small registry for the limiters, caches and statics**, `api/.tenant-shared-state`, because a gate can derive its members: the
   services from the compiled container, the statics by reflection. It checks each line against the code both ways. Discarded: a
   list in a document (the plan counted 14 limiters and there are 18), more lines in `.tenancy-table-policy`, whose members are
   tables, and a list of every mutable property, too long to be read.
5. **No gate for the browser.** It stores nothing of an organization and a change of organization loads the page again. The rule is
   in `pwa/CLAUDE.md`. Discarded: a list of the files that may reach `localStorage`, which would say who stores and not what.
6. **The placeholders of a single organization**: a comment of `AccessWall`, a line of `docs/source-tree-analysis.md` and the pending
   design in `docs/bounded-contexts.md`. `OrganizationRepository::count()` and `findTheOnlyOne()` stay: a command may leave the option
   out while there is one organization. The guards of the backfills are in merged migrations alone and stay there.

**What the classification found.** The line of `cache_items` said it held the limiters. It does not: they are in the container's
filesystem. It holds the checkpoints of the schedules and the standing conditions of the scanner. No key is a value two
organizations hold without the organization in it.

## Acceptance and what goes red without it

| Clause | Test |
| --- | --- |
| a line that puts its isolation off is refused, in any registry and any place of the line | `TenancyRegistryGrammarGateTest::aLineThatLeavesSomethingToIsolateLaterIsRefused`, 11 cases |
| the same line in the files production reads stops a further organization, one case for each registry | `RegistryIsolationDebtsFunctionalTest::aLineOutsideTheGrammarIsADebt` |
| what ships owes nothing | `ProvisionOrganizationFunctionalTest`, `RegistryIsolationDebtsFunctionalTest` over the container's own reader |
| a member nobody classified fails and is told how to isolate it | `TenancyRegistryRules::UNCLASSIFIED`, asserted in the four rule tests |
| each limiter, cache and static is classified as it is keyed | `TenantSharedStateGateTest`; each rule broken in `SharedStateRulesGateTest` |
| the roadmap page and both catalogues agree | `roadmapWords.test.ts`, `i18n-catalogue-parity.test.ts` |

## Verification

| Check | Exit |
| --- | --- |
| `make php.stan` | 0 |
| `make -k php.quality.dry-run` on the final code | 2, for `composer.check.missing-deps` alone: the local image has no `apcu`; CI runs it and it passes |
| `make php.unit`, whole | 0: 9550 tests, 21 skipped |
| `make php.behat`, whole | 0: 802 scenarios |
| `npx vitest run`, whole | 0: 4473 passed, 1 skipped |
| `npm run lint`, `lint:graph`, `typecheck`, `format` | 0 |
| `make bmad.status.audit`, `make secrets.scan`, `make secrets.scan.diff` | 0 |

**Shown red first:** the eleven lines the parser now refuses were accepted before the change, eleven failures. The gate of the shared state failed over
an empty registry. Then, on the tree and one at a time: a limiter of an organization called shared, a shared one called an
organization's, and a line taken out; each was reported by name.

**Not run:** Playwright on this machine (CI runs it and it passes), a build of the production image, and any deployment.

## Whole-epic adversarial pass

Three independent reads of the whole epic over `c03f5b58`, 2026-12-30, by reviewers who had written none of it. **No GRAVE, and none found
a way for one organization to read, change or destroy another's rows.** They read the code and ran nothing: no runtime,
concurrency, real restore or real mail.

| Read | Found | Fixed in |
| --- | --- | --- |
| Requests and people | 1 MAJOR, 3 MINOR | mt-20, `fix/iam-organization-cannot-retire-an-account` |
| Database and background work | 1 MAJOR, 1 MINOR | the restore in mt-21, `fix/deploy-restore-says-what-it-undoes`; the fair turns of the administrators' alerts in mt-20 |
| Data life and operation | 1 MAJOR (the same restore), 2 MINOR | mt-21 |

mt-20 and mt-21 are pull requests of their own and add themselves to `stories.yaml`; this one is merged after both.

## Where the review layers ran

Pending: the Blind Hunter, the Edge Case Hunter and the Acceptance Auditor have not run over this pull request.
