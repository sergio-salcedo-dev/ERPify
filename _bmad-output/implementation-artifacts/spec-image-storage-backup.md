---
title: Back up and restore the stored images
status: in-review
branch: chore/image-storage-backup-7xs3
---

# Back up and restore the stored images

## Intent

`make backup.prod` dumped Postgres only, so a restore brought back bank logos and user avatars as rows over
bytes that did not exist. The backup now archives those bytes and the restore puts them back, without the pair
undoing the erasure of a document.

## State found

- `document_storage` has no backup either. That is a recorded, open item with its own owner; ingest is closed in
  production until a restore is proven. Out of scope here, and the new gate names it as open.
- restic is the operator's offsite hook and the erasure ledger's client, not a mechanism the backup script owns.
  The images therefore join the existing script, lock, retention and hook.
- The restore drill is a checklist in `docs/vps-deployment.md`; there is no drill script to extend.

## Decisions

Recorded in `docs/adr/images-vs-documents-conservation-contract.md` D10 (what is archived, order, replacement,
previews) and `docs/vps-deployment.md` § Backups (failure behaviour, overrides). In short:

1. The dump comes first and its rows decide what is archived.
2. Page previews are excluded by row and their rows are dropped at restore.
3. A live image without intact bytes fails the run after the offsite copy; so does an archive that cannot be made,
   and the dump still goes offsite with an empty second path.
4. A stamp that cannot bring every image back is refused, or accepted through `IMAGE_ARCHIVE_OVERRIDE`.
5. The store is replaced as a whole, inside the window in which the writers are stopped.

Owner decision left open: avatars that come back after an erasure, or after their owner removed or replaced them (`PRODUCTION_SECURITY_CHECKLIST.md` §7).

Authority: backing up the volume was approved by the owner (2026-12-24/25). The rest of this list, the limit on
older dumps and the 14-day deadline are each a (decision by director under the owner's delegation).

## Acceptance criteria and tests

| # | Criterion | Test |
|---|---|---|
| 1 | The archive holds the dump's fungible images and no preview | `BackupProdImagesGateTest::theArchiveHoldsTheImagesOfTheDumpAndNeverAPagePreview` |
| 2 | The hook receives both files | `BackupProdImagesGateTest::theOffsiteHookIsHandedBothArtifacts` |
| 3 | Images that cannot be archived fail the run after retention and the hook, which gets the dump alone | `imagesThatCannotBeArchived…`, `aDumpWithNoImageTable…` |
| 4 | A lost or damaged live image fails the run; one deleted meanwhile does not | `aLiveImageWhoseBytesAreGone…`, `aLiveImageWhoseBytesDoNotMatch…`, `anImageDeletedSinceTheDump…` |
| 5 | An archive expires with its dump, and a killed run's work directory is swept | `anExpiredDumpTakesItsImagesWithIt`, `whatAKilledRunLeftBehindIsSwept` |
| 6 | The restored store is the archive's and nothing else | `RestoreProdImagesGateTest::theStoreBecomesTheArchivesAndNothingElseSurvives` |
| 7 | Missing or damaged archive refused with nothing stopped; the override restores what is intact | `aStampWithNoArchive…`, `theMissingArchiveOverride…`, `aDamagedArchive…` |
| 8 | A database that rolled back keeps its store; a store not put in place holds the stack | `aDatabaseThatRolledBack…`, `aRestoredDatabaseWhoseStore…` |
| 9 | A run over a held stack, or one interrupted in `pg_restore`, starts no writer; a complete one does | `RestoreProdRecoveryModeGateTest::aRunOverAHeldStack…`, `anInterruptedPgRestore…`, `aCompleteRestoreStarts…` |
| 10 | A full disk or volume stops nothing and is not reported as damage | `aFullDiskIsNotReported…`, `aVolumeThatCannotTakeTheImagesStopsNothing`, `bytesThatArriveAltered…` |
| 11 | A swap cut half-way loses nothing, and its leftovers are tidied by the next run | `aStoreSetAsideByAKilledRun…`, `whatAKilledRestoreLeftOnTheVolumeIsTidied` |
| 12 | An override keeps what the live store holds intact | `aDamagedArchiveIsRefused…`, `alteredLiveBytes…`, `aListThatDoesNotReachTheVolume…` |
| 13 | A deletion the backup recorded, or a stamp with no images, needs no override | `aDeletionTheBackupRecorded…`, `aStampWithNoImages…` |
| 14 | A production volume has a backup or a reason | `ProdVolumeBackupGateTest` |

## Verification

Checks on the final tree (exit codes):

- `make php.cs-fixer.dry-run php.cs.dry-run php.rector.dry-run php.md php.stan` 0; `make shell.lint` 0;
  `make php.lint.volume-backup php.lint.gate-placement php.lint.project-context` 0.
- `make php.unit` 0 (7362 tests, 19 skipped). After it, only three docblock lines and the text of this record changed.
- Not run: `make php.behat` (no change under `api/src` or `api/features`), the PWA checks, and the whole
  `make php.quality`, which was run on the first version only (2, red on `composer.check.missing-deps` alone: the
  local image has no apcu). CI is the arbiter.

Tests seen red first: 21 cases failed against the reviewed scripts, and the four on a held stack and an interrupted
`pg_restore` also fail against the `restore-prod.sh` that `main` has, so that defect predates this change.

Falsified, each turning a named test red:

- the preview `DELETE` with no `WHERE`, or with `IS NULL`; the lost-row `DELETE` removed, or without `USING`; the
  live-image query matching nothing, or reading previews too;
- the digest check of the unpacked store, the check on the length of its list, and the look into the live store removed;
- the hold cleared before the swap, not inherited from a stopped stack, or not set before `pg_restore`;
- `umask 077` dropped, a failing hook swallowed, `ALLOW_PROD_RESTORE` not asked for;
- from the first version: a planted volume, a commented-out install step, previews archived, a loss that is not fatal.

Rehearsal on a project of its own with the production overlay (`compose.yaml`, `compose.prod.yaml`,
`compose.rehearsal.yaml`), Postgres 19 and a real `rest-server` erasure ledger, driven over HTTPS. On the first version:

- a bank logo and an avatar were uploaded, backed up, then deleted and replaced; the restore brought both back, with
  the digests served before the backup, the avatar byte for byte;
- a preview row with its bytes was in neither the archive nor the restored store and table;
- a person (a seeded row, the avatar uploaded over HTTP) erased after the backup came back with the avatar, and
  re-running the erasure deleted both again;
- a missing and a damaged archive were refused, and a non-local `SERVER_NAME` refused the run.

Repeated after the review, on the patched scripts:

- an archive of garbage with its override: both live pictures and both rows kept;
- a ledger that could not be opened held the stack; a second run whose `pg_restore` really failed (a read-only
  database) left it held; a complete run started every writer;
- SIGTERM while `pg_restore` waited for a lock, which then committed: exit 130, writers stopped, the dump's rows in
  place; the re-run completed;
- a swap cut between its renames, with the application started since and no archive: both pictures and rows kept;
- the runbook's commands for a lost image, both ways out, ended in a green backup.

That rehearsal also showed that `compose ps -q` counts one-off containers, so a leftover ledger replay would have
passed for a running writer. The check now filters them. That filter was tried on real containers of the development
stack, not in a second rehearsal.

Not proven: the real production image (the rehearsal used the dev image with the application copied in, as
`www-data`), a VPS, a real offsite copy and a restore from it, realistic sizes and timings, the typed phrases, and a
preview produced by the renderer (the row and bytes were planted).

## Where the review layers ran

Blind Hunter, Edge Case Hunter and Acceptance Auditor ran on 2026-12-25 at `f47a8872`. Two findings were GRAVE, both
in the restore's hold logic (a re-run that fails over a held stack; a signal inside `pg_restore`), and both are fixed
in this pull request, as are the others. What stays open is the owner's decision on avatars.
