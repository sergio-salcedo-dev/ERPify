---
title: 'mt-15: Closure, nothing is isolated later'
type: 'chore'
created: '2026-12-30'
status: 'done'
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
   recipe is. It refuses those words, to the right of ` => `, and not the idea said in others. Discarded: dropping them from the grammar alone, because a note of an `identity` or `platform` line is free text and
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
6. **A table that names an organization and has no policy says why**, in the gate and in provisioning. Two do, both queues a schedule works
   through for every organization: the alerts owed to administrators and the re-sweeps.
7. **The address leaves the limiters' store.** `password_recovery_per_email` and `recovery_throttle_audit_per_email` keep an HMAC of
   the canonical address, as the invitation limiters do; every spelling still shares one budget. `login_local` and `login_global`,
   which are this application's and not Symfony's, already stored one.
8. **The placeholders of a single organization**: a comment of `AccessWall`, a line of `docs/source-tree-analysis.md` and the pending
   design in `docs/bounded-contexts.md`. `OrganizationRepository::count()` and `findTheOnlyOne()` stay: a command may leave the option
   out while there is one organization. The guards of the backfills are in merged migrations alone and stay there.

**What the classification found.** The line of `cache_items` said it held the limiters. It does not: they are in the container's
filesystem. It holds the checkpoints of the schedules and the standing conditions of the scanner. No key is a value two
organizations hold without the organization in it, except a person, an address and a token, shared on purpose. The token may be an
invitation's id, an organization's row, spent before any organization is known.

## Acceptance and what goes red without it

| Clause | Test |
| --- | --- |
| a line that puts its isolation off is refused, in any registry and any place of the line | `TenancyRegistryGrammarGateTest::aLineThatLeavesSomethingToIsolateLaterIsRefused`, 11 cases |
| the same line in the files production reads stops a further organization, one case for each registry | `RegistryIsolationDebtsFunctionalTest::aLineOutsideTheGrammarIsADebt` |
| what ships owes nothing | `ProvisionOrganizationFunctionalTest`, `RegistryIsolationDebtsFunctionalTest` over the container's own reader |
| a table that names an organization and has no policy says why, in both readers | `TenancyTableRulesGateTest`, `RegistryIsolationDebtsFunctionalTest::aLineOutsideTheGrammarIsADebt` |
| a line of the bypass list cannot put the predicate off | `TenantBypassAllowlistGateTest` |
| what a controller's action takes, or a factory, a configurator or a wrapper hands on, has its holder | `DumpedContainerGateTest` |
| the stored key of a limiter does not carry the address | `LimiterKeysOfAnAddressTest` |
| a member nobody classified fails and is told how to isolate it | `TenancyRegistryRules::UNCLASSIFIED`, asserted in the four rule tests |
| each limiter, cache and static is classified as it is keyed | `TenantSharedStateGateTest`; each rule broken in `SharedStateRulesGateTest` |
| the roadmap page and both catalogues agree | `roadmapWords.test.ts`, `i18n-catalogue-parity.test.ts` |

## Verification

| Check | Exit |
| --- | --- |
| `make php.stan` | 0 |
| `make -k php.quality.dry-run` on the final code | 2, for `composer.check.missing-deps` alone: the local image has no `apcu`; CI runs it and it passes |
| `make php.unit`, whole | 0: 9640 tests, 21 skipped |
| `make php.behat`, whole | 0: 799 scenarios |
| `npx vitest run`, whole | 0: 4466 passed, 1 skipped; a run beside other suites had two failures in the profile panels, which pass alone and in this run |
| `npm run lint`, `lint:graph`, `typecheck`, `format` | 0 |
| `make bmad.status.audit`, `make secrets.scan`, `make secrets.scan.diff` | 0 |

**Shown red first:** of the eleven lines the parser refused at first, eight were accepted before the change and three were refused with another
message. The gate of the shared state failed over
an empty registry. Then, on the tree and one at a time: a limiter of an organization called shared, a shared one called an
organization's, and a line taken out; each was reported by name. After the review: 41 failing cases before the code, and a cache, a
limiter and the sweep connection injected into a controller's action, each reported on the real container and taken out again.

**Not run:** Playwright on this machine (CI runs it and it passes), a build of the production image, and any deployment.

## Found by the whole suite on the merged tree

A time bound that ended right before a nested transaction refused its savepoint after DBAL had counted the level, so the request ended with a
transaction nobody undid. The erasure from the console, which mt-20 put under such a bound, showed it. `StatementDeadlineConnection` lets through what
opens or closes a nested transaction, and the settings the row-level security sends ahead of it; the next statement or the commit is refused.
`NestedTransactionUnderATimeBoundTest::aTimeThatEndsAroundANestedTransactionLeavesNoneOpen`, red before with two levels open.

## Whole-epic adversarial pass

Three independent reads of the whole epic over `c03f5b58`, 2026-12-30, by reviewers who had written none of it. **No GRAVE, and none found
a way for one organization to read, change or destroy another's rows.** They read the code and ran nothing: no runtime,
concurrency, real restore or real mail.

| Finding | Closed in |
| --- | --- |
| MAJOR. An administrator who deactivates somebody retires their account in every organization, and a later invitation gets a dead link | closed in #1492 (mt-20) |
| MAJOR. A restore for one organization brings back, in all of them, people, access, roles and invitations taken away since, and says only part of it. Found by two of the reads | closed in #1491 (mt-21) |
| MINOR. A lock of a person of several organizations is in nobody's trail, so its absence tells an administrator that they work elsewhere | stated in §7 by #1492 (mt-20); nobody has accepted it, and it is the owner's |
| MINOR. The erasure, the reset of a second step and the unlock do not ask again whether the actor still administers | closed in #1492 (mt-20) |
| MINOR. The alert of a locked second step sends the reader to a row that is not in the trail | closed in #1492 (mt-20) |
| MINOR. One organization that owes many alerts delays another's | closed in #1492 (mt-20) |
| MINOR. Replaying a removal after a restore erases the account when the backup has the person nowhere else | closed in #1491 (mt-21) |
| MINOR. `audit:gdpr:erase` reaches every organization and does not say so | closed in #1491 (mt-21) |

Both are on `main`, and each was checked in the code there. The epic folder stays open because mt-16 and mt-17 wait for
the owner.

## Where the review layers ran

On pull request #1490, over `dc99f1d5`: the Blind Hunter, the Edge Case Hunter and the Acceptance Auditor. No GRAVE and one MAJOR, that
the gate did not see what a controller's action takes as an argument. What they found is applied on the same pull request.
