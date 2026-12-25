---
title: 'Revoking an invitation removes the membership it granted'
type: 'fix'
created: '2026-12-25'
status: 'in-review'
---

# Revoking an invitation removes the membership it granted

Durable record: `docs/adr/identity-invitation-lifecycle.md` D15.

## Intent

The organization's member list showed people who never joined: revoking an invitation withdrew the identity
(`INVITED → REVOKED`) and left the membership the invitation had granted.

## What the tree did before

- **Created by** `SendInvitation`, in one transaction: the `INVITED` identity, its membership, the invitation.
- **Revoke** (console, by user; CLI, by invitation id): invitation and identity under row locks, the
  `INVITATION_REVOKED` audit row; the membership untouched.
- **Invite the same address again**: 422, because the `REVOKED` identity keeps the unique address. The way back is
  to erase the person and invite again; the console's revoke dialog and the command say so.
- **Expiry**: a token past its date is refused, and nothing moves the identity; it stays `INVITED`, a pending member
  that can be resent or revoked. Unchanged.
- **Erasure**: `FulfilIdentityErasure` already purges the membership; it deletes nothing when there is none.
- **Last administrator**: counts `ACTIVE` identities holding `ADMIN`; no membership is read.

## Decisions

- `RevokeInvitation` calls `PurgeUserMembership` in its own transaction, only for an identity it withdraws.
  _Discarded:_ filtering the list; a reaction to `InvitationRevoked`; a second use case that deletes the same row.
- The address stays taken until the erasure. _Discarded:_ reviving a `REVOKED` identity, which reopens a terminal
  state of the ADR.
- A data migration corrects the existing rows; `down()` rebuilds them. _Discarded:_ a console sweep.
- No aggregate boundary and no persistence strategy changes.

## Acceptance → evidence

| Criterion | Evidence |
|---|---|
| A revocation leaves no membership, by user and by id | `RevokeInvitationMembershipTest`, `InvitationCliFunctionalTest`, `invitation_revoke.feature` |
| A person in service keeps the membership when a stray invitation is retired | `RevokeInvitationMembershipTest` |
| The member list no longer shows the person, and still shows others pending | `invitation_revoke.feature` |
| The address can be invited again after the erasure, with one membership | `InvitationCliFunctionalTest`, `invitation_revoke.feature` |
| Accepting while revoking ends in one outcome, in both orders | `AcceptRacingARevocationFunctionalTest` (two processes, the second seen waiting on the first) |
| Existing rows are corrected and the migration reverses | `Version20261225223000` run up, down, up over seeded rows |

Falsified: with the purge moved ahead of the status check, the "person in service" test fails; without the row lock on
the invitations read, the race test fails.

## Verification

On the tree merged with main `6e441e28`:

- `make php.stan`: 0.
- `make -k php.quality` and `make -k php.quality.dry-run`: 2, the only red `composer.check.missing-deps`, which cannot
  run in this container (no `apcu`). The one new import under `api/src` is the application's own; CI decides that target.
- `make php.unit`: 0 (7631 tests, 19 skipped). A first run was 2, twelve failures in the tests that go through the running
  server: a quality gate had cleared the dev container cache under it. Green after restarting that container.
- `make php.behat`: 0 (767 scenarios).
- Migration up, down, up over seeded rows: 0; `make db.diff` finds no changes.
- Not run: the PWA suites, since `pwa/` does not change on this branch.

## Also in this pull request

`_bmad-output/specs/spec-i18n/` is deleted: its twelve stories are merged. Its decisions and the owner's four open
questions are in `docs/adr/i18n.md`, the terms in `docs/rules/spanish-glossary.md`, the stored language in
`docs/adr/user-preferences.md`.

## Where the review layers ran

Pending: none of the three has run.
