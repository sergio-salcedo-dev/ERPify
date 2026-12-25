---
title: 'Revoking an invitation removes the membership it granted'
type: 'fix'
created: '2026-12-25'
status: 'done'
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
- A data migration corrects the existing rows; `down()` rebuilds the memberships. It also withdraws the identities left
  `INVITED` by the revocations made between `b12d8e7275` and `aede857d0a`, which pulled the invitation alone.
  _Discarded:_ a console sweep.
- `AcceptInvitation` reads the identity under its row lock. With two live invitations for one person, the acceptance of
  one and the revocation of the other share no other row.
- `RevokeInvitation` and `ResendInvitation` lock the identity before they publish. Publishing holds the projections'
  checkpoint row to the commit, so publishing first deadlocked with an acceptance holding the person: the race test
  returned `40P01` before the order changed.
- No aggregate boundary and no persistence strategy changes.

## Acceptance → evidence

| Criterion | Evidence |
|---|---|
| A revocation leaves no membership, by user and by id | `RevokeInvitationMembershipTest`, `InvitationCliFunctionalTest`, `invitation_revoke.feature` |
| A person in service keeps the membership when a stray invitation is retired | `RevokeInvitationMembershipTest` |
| The member list no longer shows the person, and still shows others pending | `invitation_revoke.feature` |
| The address can be invited again after the erasure, with one membership | `InvitationCliFunctionalTest`, `invitation_revoke.feature` |
| Accepting while revoking ends in one outcome, in both orders | `AcceptRacingARevocationFunctionalTest` (two processes, the second seen waiting on the first) |
| The same with two live invitations, one accepted while the other is revoked | `AcceptRacingARevocationFunctionalTest`, `AcceptInvitationTest` |
| Every path locks the invitation, then the identity, then publishes | `RevokeInvitationIdentityWithdrawalTest`, `ResendInvitationTest` |
| A revoked administrator is demoted, erased and invited again | `InvitationCliFunctionalTest` |
| Existing rows are corrected and the migration reverses | `Version20261225223000` run up, down, up over seeded rows of both kinds and five controls |

Falsified: with the purge moved ahead of the status check, the "person in service" test fails; without the row lock on
the invitations read, the race test fails; with the acceptance reading the identity unlocked, both two-invitation cases
fail.

## Verification

On the tree merged with main `6e441e28`:

- `make php.stan`: 0.
- `make -k php.quality`: the only red left is `composer.check.missing-deps`, which cannot run in this container (no
  `apcu`); CI decides it. `php.md`, `php.cs.dry-run` and `php.lint.stacked-docblock` were red once and are 0 after the fix.
- `make php.unit`: 0 (7636 tests, 19 skipped), with the php container restarted after the quality sweep.
- `make php.behat`: 0 (767 scenarios).
- Migration up, down, up over seeded rows of both kinds and five controls: 0; `make db.diff` finds no changes.
- Not run: the PWA suites, since `pwa/` does not change on this branch.

## Also in this pull request

`_bmad-output/specs/spec-i18n/` is deleted: its twelve stories are merged. Its decisions and the owner's four open
questions are in `docs/adr/i18n.md`, the terms in `docs/rules/spanish-glossary.md`, the stored language in
`docs/adr/user-preferences.md`.

## Where the review layers ran

The three ran on #1441 at `990de4da`: no GRAVE and no MAJOR. Every patch they asked for is applied in the same pull
request. The lock order before publishing came from the test written for the first of them.
