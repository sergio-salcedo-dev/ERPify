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
3. A live image without intact bytes fails the run after the offsite copy; a failed archive fails it at once.
4. A stamp that cannot bring every image back is refused, or accepted through `IMAGE_ARCHIVE_OVERRIDE`.
5. The store is replaced as a whole, inside the window in which the writers are stopped.

Owner decision left open: avatars in backups after an erasure (`PRODUCTION_SECURITY_CHECKLIST.md` §7).

## Acceptance criteria and tests

| # | Criterion | Test |
|---|---|---|
| 1 | The archive holds the dump's fungible images and no preview | `BackupProdImagesGateTest::theArchiveHoldsTheImagesOfTheDumpAndNeverAPagePreview` |
| 2 | The hook receives both files | `BackupProdImagesGateTest::theOffsiteHookIsHandedBothArtifacts` |
| 3 | A missing store or an unknown dump fails the run before the hook | `aStoreThatIsNotThere…`, `aDumpWithNoImageTable…` |
| 4 | A lost or damaged live image fails the run; one deleted meanwhile does not | `aLiveImageWhoseBytesAreGone…`, `aLiveImageWhoseBytesDoNotMatch…`, `anImageDeletedSinceTheDump…` |
| 5 | An archive expires with its dump, and a killed run's work directory is swept | `anExpiredDumpTakesItsImagesWithIt`, `whatAKilledRunLeftBehindIsSwept` |
| 6 | The restored store is the archive's and nothing else | `RestoreProdImagesGateTest::theStoreBecomesTheArchivesAndNothingElseSurvives` |
| 7 | Missing or damaged archive refused with nothing stopped; the override restores what is intact | `aStampWithNoArchive…`, `theMissingArchiveOverride…`, `aDamagedArchive…` |
| 8 | A database that rolled back keeps its store; a store not put in place holds the stack | `aDatabaseThatRolledBack…`, `aRestoredDatabaseWhoseStore…` |
| 9 | A production volume has a backup or a reason | `ProdVolumeBackupGateTest` |

## Verification

Checks on the final tree (exit codes):

- `make -k php.quality` 2 and `make -k php.quality.dry-run` 2, each red on `composer.check.missing-deps` alone: the
  local image has no apcu. No `use` under `api/src` changed. CI is the arbiter.
- `make php.stan` 0, `make php.md` 0, `make php.lint.volume-backup` 0, `make php.lint.gate-placement` 0.
- `make php.unit` 0 (whole suite).
- `make shell.lint` 2 locally, with no finding in a file this change touches: shellcheck 0.12 reports SC2337, a check
  the runner's version does not have, on three lines of `lib/prod-env.sh` and `story-claim-check.sh`.
- Not run: `make php.behat` (no change under `api/src` or `api/features`), the PWA checks.

The gate was falsified: a planted volume, a commented-out install step, previews let into the archive and a loss that
does not fail the run each turn it red.

Rehearsal on a project of its own with the production overlay (`compose.yaml`, `compose.prod.yaml`,
`compose.rehearsal.yaml`), Postgres 19 and a real `rest-server` erasure ledger, driven over HTTPS:

- a bank logo and an avatar were uploaded, backed up, then deleted and replaced; the restore brought both back, with
  the digests served before the backup, the avatar byte for byte;
- a preview row with its bytes was in neither the archive nor the restored store and table;
- a person (a seeded row, the avatar uploaded over HTTP) erased after the backup came back with the avatar, and re-running the erasure deleted both again;
- a missing and a damaged archive were refused; the `archive_missing` override left no row without bytes, and the next
  backup was green;
- a store whose swap was cut half-way was repaired by the next restore;
- an unreachable ledger left the writers stopped; a non-local `SERVER_NAME` refused the run.

Not proven: the real production image (the rehearsal used the dev image with the application copied in, as
`www-data`), a VPS, a real offsite copy and a restore from it, realistic sizes and timings, the typed phrases, and a
preview produced by the renderer (the row and bytes were planted).

## Where the review layers ran

Pending: Blind Hunter, Edge Case Hunter and Acceptance Auditor have not run.
