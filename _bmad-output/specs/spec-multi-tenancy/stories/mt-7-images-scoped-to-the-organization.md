---
title: 'mt-7: Images scoped to the organization'
type: 'feature'
created: '2026-12-29'
status: 'in-review'
baseline_commit: 'bc06f9d4'
route: 'dispatch'
context:
  - '{project-root}/_bmad-output/specs/spec-multi-tenancy/SPEC.md'
  - '{project-root}/_bmad-output/specs/spec-multi-tenancy/story-plan.md'
  - '{project-root}/docs/adr/image-read-route-contract.md'
  - '{project-root}/docs/adr/images-vs-documents-conservation-contract.md'
---

## Intent

**Problem:** an `image` row says whose it is nowhere, so any session reads any picture whose id it holds: another company's
logo, or a person's face.

**Approach:** the recipe of `docs/rules/database.md` over a column that may be empty. A bank's logo and a document's preview
carry their organization; an avatar is a person's and carries none. Nobody in a request can reach a row of nobody except by the
one id its owner's row gives.

## Whose row it is

| Image | `organization_id` | Who reads it |
| --- | --- | --- |
| a bank's logo | the bank's | `GET /images/{imageId}`, signed in to that organization |
| a preview of a document | the document's | the document's own route |
| an avatar | none | `GET /backoffice/users/{id}/avatar`: the person, or `users.read` where they are a member |
| one nobody holds (a failed attach, a replaced picture waiting for its release) | none after the migration | nobody |

An avatar with an organization would be wrong twice: a person of two has one face, and leaving the organization that happened to
be in context when it was uploaded would take the picture away.

## Decisions

All are (decision by director under the owner's delegation) unless the line says otherwise.

1. `Image` takes `?string $organizationId` with no default; the holder (`ImageHolder`) says whose its pictures are. *Discarded:* a
   `kind` on the image, which the module refuses by construction; two tables.
2. The shared route names the organization in context, so a row of nobody is absent there like another organization's.
3. An avatar is read in `provenBy(<image id of the user's row>)`, after the membership check. The read policy also asks for
   `organization_id IS NULL`, so that a proven id can never show another organization's logo.
4. A row of nobody is written only by a connection that acts for nobody (`IS NOT DISTINCT FROM`, the shape of `audit_log`). The
   repository steps out of the organization to write one. An insert that *forgot* its organization inside a request is refused.
5. The policy compares with `required_organization()`: a worker that names nobody gets an error, not "no derivative left", which it
   would record as an erased document's previews being gone.
6. The release deletes the row by id on the `sweep` connection (`ImagesOfEveryOrganization`). A message that names an organization
   ends no image of another: it is compared before the bytes go, because they cannot be brought back, and refused. One that names
   none (a schedule, a console erasure) has nothing to compare. *Discarded:* a policy that lets rows of nobody be deleted.
7. `CHECK (origin_id IS NULL OR organization_id IS NOT NULL)`: a preview always has an organization.
8. `ImageDeletionRequested` stays a plain event, with no organization and no `CHECK` on the log: half of them are about a person.
9. No key from `bank.logo_image_id` or `identity_user.avatar_image_id` to `image`: the row outlives its holder until its release.
10. `actingForNobody()` is one more way out of the organization, so its callers are pinned like those of `within()`: there is one, the
    insert of an image of nobody, and it refuses while any other write waits in the unit of work. The image commits alone and first, as
    before; the user's row, its audit row and the queued release of the old picture commit together afterwards, for the organization.

## The narrowing, and who decided it

Before this story any session could read an avatar through `GET /images/{imageId}` if it had its id; now nobody can, its owner included.
`D1:avatar` already said an avatar is read through its owner's route alone, so this closes the residual written beside it. Nobody sees
more, and nobody loses the picture. (decision by director under the owner's delegation, who tells the owner)

## Base

mt-6 and mt-8 are merged into this branch as merges, because the orphan sweep and the avatar's membership check are theirs. The pull
request opens once both are in `main`. (decision by director)

## Every process

| Who | Connection | Organization |
| --- | --- | --- |
| logo set, replaced; the shared route | application | in context |
| avatar set, replaced | application, acting for nobody during the insert | none |
| avatar read | application, by the proven id | none |
| compensation of a failed attach; erasure of a person; bank deleted | application; they publish and read no `image` | the stamp of whoever is in context, unused |
| preview kept, found, discarded | application | in context |
| release of an erased document's previews | application, inside `OrganizationScope::within()` | the document's |
| orphan search over origins | `sweep` to list `(organization, origin)`, then `within()` | the image's own |
| `DeleteImageOnDeletionRequested` | `sweep` | any and none |
| backup, restore, `images_forget_rows` | owner | none |
| fixtures, probes through Caddy | owner | they plant or count their own rows |

## Migration

Adds the column; a logo takes its bank's organization; a preview its document's; an avatar and a row nobody holds keep none.
`up()` refuses only a preview of a document that is gone when there is not exactly one organization: every other row says whose it is.
`down()` refuses any image with more than one organization, because the previous version shows it to whoever has its id. The two differ
and the way back up stays open: `up()` needs no count for rows that have a holder. Then the foreign key, the unique
`(organization_id, origin_type, origin_id, origin_part)`, a plain index led by the organization, the `CHECK` and the two policies.
`idx_image_origin` stays: the orphan search is by origin across organizations.

**The previous release over the new schema**

| Who | What happens |
| --- | --- |
| its `php`: a logo, own or foreign | own: served; foreign: absent |
| its `php`: an avatar | absent: initials instead of a face |
| its `php`: any upload | refused (42501), a 500; the stored bytes stay behind with no row |
| its workers: orphan search, release of previews | refused with an error; nothing is deleted or recorded as done |
| its workers: a release of a logo | works |
| its workers: a release with no organization | bytes deleted, then an error: retried, then `failed`; a replay by this release ends it |
| its workers: a release of an avatar | bytes deleted, **the row stays and the message reads as done**: a digest and two dimensions, no picture |

Seen by running that release's own classes (`bc06f9d4`: `DeleteImage`, `CanonicalImageFinder`, `UploadImage`, the two sweep handlers)
over the migrated schema as `erpify_app`, with and without an organization in context.

No live file is deleted. The last row cannot be refused without a 500 where another's id must read as absent; workers are stopped
before migrating. The guide's statement lists the rows nobody holds, and the backup, which already fails on a row without bytes and
names it, tells which of them to delete.

## Same bytes in two organizations

Nothing is shared: the id, the storage key and the row are minted per upload; there is no unique on the digest; the `ETag` is only sent
with a picture the caller may read.

## Shared limits

Read and write budgets are per person and route. There is no cap on stored bytes, per organization or in all; a bank holds one logo and a
person one avatar. The missing cap is a line of the checklist's §7, pending the owner. The one-line-a-minute window of read failures is
per worker process and says that the storage fails, which is nobody's in particular: it stays as it is.

## Owed to mt-18

`ImageDeletionRequested` carries no organization when what it ends is of nobody, or when a schedule or a console asked for it. So the
closed list of aggregate types whose event may have none has to hold `Shared.Image`.

## Tests

| What | Where |
| --- | --- |
| foreign logo and any avatar = absent, status, headers and body | harness G3 (`shared_image_get`) |
| the same with the real digest in `If-None-Match` | `ImageOfAnotherOrganizationRevalidationTest` |
| avatar: a reader of the same organization; a reader of another | harness G3 (`backoffice_user_avatar_get`) |
| avatar: read under whichever organization | `DoctrineImageRepositoryTest`; the same person in two organizations is mt-12's acceptance |
| a logo attached while it migrates: found and repaired by the guide's statements | `ImageOrganizationMigrationFunctionalTest` |
| each predicate removed, as the owner; each policy, as the application | `DoctrineImageRepositoryTest`; `RowSecurityEfficacyGateTest` |
| a proven id shows no logo; it lets nothing be written, locked or deleted | `RowSecurityEfficacyGateTest` |
| an insert without its organization inside a request is refused | `RowSecurityEfficacyGateTest` |
| release of a logo, a preview, an avatar, with and without a stamp, under the real roles | `DeleteImageIntegrationTest` |
| the orphan search with two organizations, one true orphan; one id held by both, across a page | `DocumentDerivativesFunctionalTest` |
| a person erased while another organization is in context | `UserAvatarFunctionalTest` |
| migration: each kind of row, refusal, down, up | `ImageOrganizationMigrationFunctionalTest` |
| plans of the four reads as each role, two organizations, ANALYZEd | `ImagePlansUnderThePolicyFunctionalTest` |

## Falsified

Each of these, changed by hand, reds the test that names it: the organization taken out of each of the three reads of the
repository, and "of nobody" out of the fourth; the comparison of the message's organization with the image's; the insert of an
avatar without acting for nobody; each of the three conditions that keep that insert alone; the ownership read that fails, swallowed or
asked after the bytes; the cursor of the orphan search over the id alone; five ways of loosening either policy (`TenancyTablePolicyGateTest`).
