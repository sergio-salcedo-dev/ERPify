<?php

declare(strict_types=1);

namespace Erpify\Iam\Identity\Application;

use Erpify\Iam\Identity\Domain\Entity\ErasureResweep;
use Erpify\Iam\Identity\Domain\Exception\AccountNotManageable;
use Erpify\Iam\Identity\Domain\Exception\AdministrationNoLongerHeld;
use Erpify\Iam\Identity\Domain\Exception\AdministratorErasureRequiresDemotion;
use Erpify\Iam\Identity\Domain\Exception\SelfErasureForbidden;
use Erpify\Iam\Identity\Domain\Exception\UserNotFound;
use Erpify\Iam\Identity\Domain\Repository\ActiveAdministratorDirectory;
use Erpify\Iam\Identity\Domain\Repository\ErasureResweepRepository;
use Erpify\Iam\Session\Application\PurgeUserSessions;
use Erpify\Organization\Membership\Application\PurgeUserMembership;
use Erpify\Shared\Audit\Application\ActorAnonymisationResult;
use Erpify\Shared\Audit\Application\ActorContextFactory;
use Erpify\Shared\Audit\Application\AuditLogger;
use Erpify\Shared\Audit\Application\AuditSubjectTrailErasure;
use Erpify\Shared\Audit\Domain\AuditErasureEvidence;
use Erpify\Shared\Audit\Domain\AuditLevel;
use Erpify\Shared\Audit\Domain\AuditResource;
use Erpify\Shared\Event\Application\EventStoreSubjectAnonymiser;
use Erpify\Shared\Event\Application\SubjectPseudonym;
use Erpify\Shared\Event\Application\SubjectPseudonymisation;
use Erpify\Shared\Persistence\Application\TransactionManager;
use Erpify\Shared\Privacy\Application\ErasedPersonReferences;
use Erpify\Shared\Privacy\Application\PersonReferenceErasure;
use Erpify\Shared\Tenancy\Application\TenantContext;
use Erpify\Shared\Tenancy\Application\TenantNotInContext;
use Erpify\Shared\Uuid\Domain\Uuid;

/**
 * Fulfils a GDPR "right to erasure" request against one subject as a single atomic operation — the identity
 * and its audit trail are de-identified as one unit. It chains, in one transaction: the administrator refusal,
 * the hard-delete of every invitation addressed to the subject ({@see EraseSubjectInvitations}), the identity
 * erasure ({@see EraseIdentitySubject} — its own transaction nests and joins), the audit-trail
 * anonymisation across **both** axes ({@see AuditSubjectTrailErasure} — rows the subject authored and rows
 * that name them, locked as one set before either is rewritten), whose DBAL runs on the same Connection the
 * EntityManager wraps, so they commit or roll back with the rest, the hard-delete of the subject's sessions
 * ({@see PurgeUserSessions}), the anonymisation of the reproducible business log
 * ({@see EventStoreSubjectAnonymiser}, run only for a subject whose identity was live), the hard-delete of the
 * membership that admitted them ({@see PurgeUserMembership}), the erasure of every reference another module
 * holds to them ({@see PersonReferenceErasure}, the seam each such module implements: Documents rewrites the
 * uploader and custody actor and never erases a document, the preferences row is deleted), the combined
 * compliance self-audit, and the
 * scheduling of the re-sweep ({@see ResweepErasedSubjects}) that repeats the anonymising passes for one window
 * afterwards — a request already in flight when this runs can still commit a row naming the subject, and
 * nothing inside this transaction can reach a row that does not exist yet.
 *
 * **The invitations lead rather than joining the other two purges, and that position is load-bearing.** Accepting
 * one holds the address, then the invitation, then the identity, and retires the invitation before it learns whom it
 * creates. This chain conforms, and the order it settles on — address, organization, invitation, identity, reset token
 * — is the one every other path agrees with. The organization is held only for one of its administrators, who may have
 * stopped being one since the request was admitted ({@see AdministrationLock}).
 * `ErasureLockOrderTest` and its functional sibling are what hold it there, one over the use cases and one
 * over the real adapters; nothing in the rest of the suite goes red on a reordering.
 *
 * It leads the purges and sits between the two halves of the administrator refusal, which is a trade and is
 * argued rather than assumed. A purge in front of a guard takes write locks on behalf of a transaction about
 * to abort, and the contention falls on the very pair the ordering above exists to keep apart — the rollback
 * hides the damage, the waiting does not. That is why the UNLOCKED refusal still leads: it is the one that
 * fires in the ordinary case, where the subject was already an administrator when the request arrived, and
 * there the property is preserved exactly. The refusal that DECIDES cannot lead, because deciding means
 * holding at commit, holding means locking the subject's row, and that row cannot be taken before
 * `iam_invitation` without inverting the order the accept path is unable to reverse. So the cost is paid in
 * the one case that cannot avoid it — a concurrent grant landing mid-erasure — and nowhere else.
 *
 * The three purges are here for the same reason as each other: no column in the schema references
 * `identity_user`, so deleting that row cascades nowhere and every reference owes its removal to a use case
 * rather than to a constraint. Each is consumed as its owning context's published use case — the person's
 * context orchestrates the erasure, but never reaches into how another context stores what it owns.
 *
 * Both axes are erased **here**, by the context that owns the person, rather than inside one shared
 * anonymiser: `docs/adr/audit-activity-log.md` D4 assigns erasure of a person-denoting resource to the
 * owning context, and `docs/adr/regulatory-audit-trail.md` D15 keeps the actor and subject erasures from
 * being merged into one operation.
 *
 * Erasing only the actor axis would leave the fresh pseudonym beside the real id in any row where the subject
 * is both — a role change the subject once made to their own identity is such a row — which is a reversible
 * crosswalk, not a cosmetic gap. A failure
 * in any link rolls everything back — no half-erased identity, no half-anonymised trail, no orphaned session
 * PII — and re-running is safe.
 *
 * Both compliance entries are written **here**, including the identity module's own `GDPR_SUBJECT_ERASED`,
 * and that placement is the point rather than a convenience. That entry names the subject as its resource, so
 * writing it persists the person's real id a second time; the only thing that removes that copy is the
 * resource anonymiser three lines below, which needs the pseudonym the actor pass mints. Written from inside
 * {@see EraseIdentitySubject} it would be an identifier that use case cannot erase, left to whichever caller
 * remembers — the distributed obligation `api/.person-reference-policy` exists against. Here the write and
 * the erasure share one `AuditResource` value, so they cannot name different resources.
 *
 * Two guards run before the transaction opens: the id shape ({@see Uuid::ensure} → 400 on a malformed id) and
 * the self-erasure refusal — an actor may not erase their own identity, because a subject cannot both cease to
 * exist and survive as the actor attributing its own erasure evidence. The self-erasure guard reads the actor
 * from the trusted {@see ActorContextFactory}, never a request body, so an off-request `system` actor (the CLI)
 * carries no id and can never trip it.
 *
 * Inside the transaction, one further precondition: an administrator of any organization is refused outright
 * ({@see AdministratorErasureRequiresDemotion}). Erasure is irreversible and pseudonymises the subject's whole
 * attribution, so requiring the demotion first puts an audited role change in the trail ahead of it — the
 * declared intent that erasing a peer administrator otherwise lacks. This subsumes the "keep ≥1 active ADMIN"
 * check on this path, since the last active administrator necessarily carries the role: erasure no longer
 * reasons about the administrator set, and that set invariant is enforced by the role and status transitions
 * that can actually shrink it.
 *
 * And one that only an administrator of an organization meets: a person who is a member of another one too is not
 * theirs to erase ({@see AccountActPolicy}), and it is asked ahead of the role on both sides of the lock: refusing
 * them as an administrator would say what they are in the other organization. The operator's command is outside it,
 * because it acts for the person.
 *
 * **Each pass that reaches several organizations runs twice when an administrator of one asks**: over that one's rows,
 * then over the rest. The result carries every row; the entry the organization reads carries its own and no other,
 * since a count of the rest would say that the person was known elsewhere ({@see ErasedRows}).
 *
 * Absent-id handling is deliberately delegated: this service does not throw `UserNotFound`. It returns a
 * {@see FulfilIdentityErasureResult} whose `identityErased` is `false` when nothing was live, so the HTTP
 * controller can map that to a 404 while the CLI keeps its idempotent "nothing to erase" outcome.
 *
 * Its object coupling sits above the default threshold and stays there. Every collaborator is one link of
 * the single atomic act this orchestrates — refuse an administrator, erase the identity, anonymise both
 * trail axes, anonymise the business log, purge sessions, purge the membership, purge the invitations,
 * anonymise the document references, seal the actor, schedule the re-sweep, own the transaction — and the
 * two types the resource axis speaks in are that seam's vocabulary, not extra responsibilities. Splitting the
 * chain would hide, from the one place a reader looks, that every place the subject's id is persisted is erased
 * together; that atomicity is the property the whole design rests on, and the list grows by one every time a
 * new context comes to hold a person's id.
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 * @SuppressWarnings("PHPMD.ExcessiveClassLength") the reasons of the order are most of it, and they belong beside it
 * @SuppressWarnings("PHPMD.ExcessiveParameterList") one collaborator per link of the chain, as the paragraph above
 *                                                   argues: grouping them would hide the list
 */
final readonly class FulfilIdentityErasure
{
    private const string ERASURE_ACTION = AuditErasureEvidence::ACTOR_TRAIL_ERASED;

    /**
     * The identity module's own compliance entry. It is written here rather than inside
     * {@see EraseIdentitySubject} because it names the subject as its audit resource, and the statement
     * that clears that identifier is three lines below — a use case must not persist an id it has no way
     * of erasing.
     */
    private const string SUBJECT_ERASURE_ACTION = AuditErasureEvidence::SUBJECT_ERASED;

    /**
     * The audit `resource_type` under which this context's subject appears. It lives here, not in
     * `Shared/Audit`, because "this type denotes a natural person" is knowledge owned by the context that
     * owns people — the assignment `docs/adr/audit-activity-log.md` D4 makes. The shared anonymiser is told
     * the type; it never learns what the type means. Public because the reconciler that detects a missed
     * erasure ({@see ReconcileErasedSubjectReferences}) must ask about the same type this writes.
     */
    public const string SUBJECT_RESOURCE_TYPE = 'User';

    /**
     * The audit `resource_type` of an avatar write. The id it carries is the USER's, never the image's, so the type
     * denotes a natural person and is erased with the identity: the erasure, its re-sweep and the reconciler each
     * handle it beside {@see self::SUBJECT_RESOURCE_TYPE}. The writers of this type live in this module, which is
     * where `api/.audit-resource-types` places its erasure owner.
     */
    public const string AVATAR_RESOURCE_TYPE = 'UserAvatar';

    public function __construct(
        private EraseIdentitySubject $eraseIdentitySubject,
        private AuditSubjectTrailErasure $auditTrail,
        private EventStoreSubjectAnonymiser $eventStoreSubjectAnonymiser,
        private ActiveAdministratorDirectory $administrators,
        private PurgeUserSessions $purgeUserSessions,
        private PurgeUserMembership $purgeUserMembership,
        private EraseSubjectInvitations $eraseSubjectInvitations,
        private AuditLogger $auditLogger,
        private ActorContextFactory $actorContext,
        private TransactionManager $transactionManager,
        private ErasureResweepRepository $erasureResweeps,
        private PersonReferenceErasure $personReferenceErasure,
        private AccountActPolicy $accountActs,
        private TenantContext $tenant,
    ) {
    }

    /**
     * @throws SelfErasureForbidden                 when the acting actor targets their own identity (409)
     * @throws AdministratorErasureRequiresDemotion when the subject is an administrator of any organization (409)
     * @throws AdministrationNoLongerHeld           when the acting person no longer administers the organization (403)
     * @throws AccountNotManageable                 when an administrator asks and the subject is a member of another
     *                                              organization too (409)
     * @throws UserNotFound                         when an administrator asks and the subject is nobody of theirs (404)
     */
    public function execute(string $subjectId): FulfilIdentityErasureResult
    {
        Uuid::ensure($subjectId);
        $this->refuseSelfErasure($subjectId);
        $organizationId = $this->actingOrganization();

        return $this->transactionManager->transactional(
            function () use ($subjectId, $organizationId): FulfilIdentityErasureResult {
                $this->refuseHoldingNothing($subjectId);

                return $this->erase($subjectId, $organizationId);
            },
        );
    }

    /**
     * Somebody who no longer administers is told so, and not what the person is: a refusal is answered to them only
     * after asking.
     */
    private function refuseHoldingNothing(string $subjectId): void
    {
        try {
            $this->accountActs->ensureSoleOrganization($subjectId);

            if ($this->administrators->holdsAdministratorRole($subjectId)) {
                throw AdministratorErasureRequiresDemotion::forUser($subjectId);
            }
        } catch (AccountNotManageable|AdministratorErasureRequiresDemotion|UserNotFound $refusal) {
            $this->accountActs->ensureStillAdministering();

            throw $refusal;
        }
    }

    private function erase(string $subjectId, ?string $organizationId): FulfilIdentityErasureResult
    {
        // First of the locks and last of the preconditions — see the class docblock for why
        // this chain is the member that conforms, and why the refusal still comes first.
        $address = $this->eraseSubjectInvitations->holdAddressOf($subjectId);
        $this->accountActs->ensureStillAdministering();
        $invitations = $this->eraseSubjectInvitations->erase($subjectId, $address, $organizationId);

        // The refusal above decides nothing — it takes no lock. This is the one that holds at
        // commit, and it belongs HERE and nowhere earlier: see the port for both halves.
        //
        // It is also the row the late audit writers wait on through IdentityRowLock before writing a row
        // that names the subject — the lockout, lockout-notice, recovery-throttle and recovery-secret
        // writers. That holds only while it is taken BEFORE the trail pass and held to commit: taken
        // after, a writer could commit its row between the pass and the lock, never to be redacted.
        $this->refuseHoldingTheRow($subjectId);

        // One value, three uses: the axis lock, the compliance entry's resource, and the pass that
        // clears it. Whoever writes the subject's real id into the trail is the one that clears it,
        // and they cannot disagree about which resource that is because there is only one to
        // disagree about.
        $subject = AuditResource::of(self::SUBJECT_RESOURCE_TYPE, $subjectId);

        $identity = $this->eraseIdentitySubject->execute($subjectId, $organizationId);
        // Locks both axes as one set before rewriting either — see the port for why ordering the two
        // statements individually cannot prevent the deadlock they can reach.
        $anonymisation = $this->auditTrail->beginForSubject($subject, $organizationId);
        $auditRows = new ErasedRows(
            $anonymisation->affectedRows,
            $anonymisation->affectedRows + (null === $organizationId
                ? 0
                : $this->auditTrail->goOnForSubject($subject, $anonymisation)),
        );
        $pseudonymisation = $this->pseudonymisationOf($subjectId, $anonymisation);

        $this->recordSubjectErasure($identity, $subject);

        // Same pseudonym for both axes: one person must not split into two anonymous identities.
        // It re-links nothing, because the original id is gone from both columns.
        $rows = [
            'audit' => $auditRows,
            'resource' => ErasedRows::countedBy(
                fn (?string $of): int => $this->anonymiseResourceRows($subject, $anonymisation, $of),
                $organizationId,
            ),
            ...$this->purgeSessionsThenBusinessLog($identity, $pseudonymisation, $organizationId),
            'memberships' => ErasedRows::countedBy(
                fn (?string $of): int => $this->purgeUserMembership->purge($subjectId, $of),
                $organizationId,
            ),
            'invitations' => $invitations,
        ];
        $references = $this->eraseReferences($subjectId, $organizationId);

        $result = $this->accountFor($identity, $rows, $references, $anonymisation->pseudonym);
        $this->scheduleResweep($identity, $subjectId);

        return $result;
    }

    /**
     * Files the entry with what the acting organization may read, and answers with all of it.
     *
     * @param array{
     *     audit: ErasedRows,
     *     resource: ErasedRows,
     *     events: ErasedRows,
     *     sessions: ErasedRows,
     *     memberships: ErasedRows,
     *     invitations: ErasedRows
     * } $rows
     * @param array{ErasedPersonReferences, ErasedPersonReferences} $references the acting organization's, and all
     */
    private function accountFor(
        IdentityErasureResult $identity,
        array $rows,
        array $references,
        string $pseudonym,
    ): FulfilIdentityErasureResult {
        [$ownedHere, $all] = $references;
        $result = $this->resultOf($identity, $rows, $all, static fn (ErasedRows $erased): int => $erased->total);

        if ($result->erasedAnything()) {
            $this->recordCombinedErasure($this->resultOf(
                $identity,
                $rows,
                $ownedHere,
                static fn (ErasedRows $erased): int => $erased->ownedHere,
            ), $pseudonym);
        }

        return $result;
    }

    /** Whoever grants a membership takes the row this locks, so both answers hold until the commit. */
    private function refuseHoldingTheRow(string $subjectId): void
    {
        $administersSomewhere = $this->administrators->holdsAdministratorRoleForUpdate($subjectId);

        $this->accountActs->ensureOfNoOtherOrganization($subjectId);

        if ($administersSomewhere) {
            throw AdministratorErasureRequiresDemotion::forUser($subjectId);
        }
    }

    /**
     * Both audit resource types that name the subject — the identity and its avatar writes — under the pseudonym the
     * actor pass minted, so one person never splits into two anonymous identities across them.
     *
     * The avatar rows need no lock of their own: each is written inside an avatar write that holds the identity row
     * `FOR UPDATE`, and this chain has taken that same row before it reaches here, so a writer is either committed
     * (its row is rewritten here) or waits and finds no identity to write about. They are also covered by the actor
     * clause of the row lock {@see AuditSubjectTrailErasure::beginForSubject()} takes, because a write is self-only:
     * its actor IS the subject, and an avatar row authored by anyone else would not be.
     */
    private function anonymiseResourceRows(
        AuditResource $subject,
        ActorAnonymisationResult $anonymisation,
        ?string $organizationId,
    ): int {
        return $this->auditTrail->completeForSubject($subject, $anonymisation, $organizationId)
            + $this->auditTrail->completeForSubject(
                AuditResource::of(self::AVATAR_RESOURCE_TYPE, $subject->id),
                $anonymisation,
                $organizationId,
            );
    }

    /**
     * The pseudonym the actor pass minted, bound to the subject it replaces, for the business-log pass: the same
     * pseudonym on every table, so one person never splits into two anonymous identities.
     */
    private function pseudonymisationOf(
        string $subjectId,
        ActorAnonymisationResult $anonymisation,
    ): SubjectPseudonymisation {
        return SubjectPseudonymisation::of(
            subjectId: $subjectId,
            pseudonym: SubjectPseudonym::fromString($anonymisation->pseudonym),
        );
    }

    /**
     * Every reference to the subject held by a module behind the erasure seam.
     *
     * The seam is last of the purges, and the position is the lock order its implementations rely on: their
     * rows are taken after the identity, session, audit and business-log rows this chain already holds, and no
     * flow of theirs takes any of those after one of its own.
     *
     * @return array{ErasedPersonReferences, ErasedPersonReferences} the acting organization's, and all of them
     */
    private function eraseReferences(string $subjectId, ?string $organizationId): array
    {
        if (null === $organizationId) {
            $all = $this->personReferenceErasure->eraseReferencesTo($subjectId);

            return [$all, $all];
        }

        $here = $this->personReferenceErasure->eraseReferencesTo($subjectId, $organizationId);

        return [$here, $here->with($this->personReferenceErasure->eraseReferencesTo($subjectId))];
    }

    /**
     * @param array{
     *     audit: ErasedRows,
     *     resource: ErasedRows,
     *     events: ErasedRows,
     *     sessions: ErasedRows,
     *     memberships: ErasedRows,
     *     invitations: ErasedRows
     * } $rows
     * @param callable(ErasedRows): int $reach which of the two counts the result carries
     */
    private function resultOf(
        IdentityErasureResult $identity,
        array $rows,
        ErasedPersonReferences $references,
        callable $reach,
    ): FulfilIdentityErasureResult {
        return new FulfilIdentityErasureResult(
            $identity->identityErased,
            $identity->resetTokensDeleted,
            $identity->recoverySecretsDeleted,
            $reach($rows['audit']),
            $reach($rows['resource']),
            $reach($rows['events']),
            $reach($rows['sessions']),
            $reach($rows['memberships']),
            $reach($rows['invitations']),
            $references,
            $identity->totpFactorsDeleted,
            $identity->avatarReleaseQueued,
            $reach($identity->owedAdministratorAlertsDeleted),
        );
    }

    /**
     * The organization whose administrator erases, or none for the operator, who acts for the installation. Not having
     * one is not a fault here: `identity:gdpr:erase-subject` runs for nobody in particular.
     */
    private function actingOrganization(): ?string
    {
        try {
            return $this->tenant->organizationId();
        } catch (TenantNotInContext) {
            return null;
        }
    }

    /**
     * The compliance entry naming the subject as its audit RESOURCE, written between the identity delete and
     * the pass that clears it.
     *
     * Both halves of that position are load-bearing. It comes AFTER the axis lock and the identity delete
     * because the anonymiser's `UPDATE` matches rows that already exist, and BEFORE
     * {@see AuditSubjectTrailErasure::completeForSubject()} because this entry persists the subject's real id
     * a second time and that pass is the only thing that clears it. It is a `security` entry, so it is
     * inserted synchronously on this connection rather than deferred past the statement that erases it.
     */
    private function recordSubjectErasure(IdentityErasureResult $identity, AuditResource $subject): void
    {
        if (!$identity->erasedAnything()) {
            return;
        }

        $this->auditLogger->log(
            self::SUBJECT_ERASURE_ACTION,
            AuditLevel::SECURITY,
            $subject,
            [
                'reset_tokens_deleted' => $identity->resetTokensDeleted,
                'recovery_secrets_deleted' => $identity->recoverySecretsDeleted,
                ...$this->secondFactorEvidence($identity),
            ],
        );
    }

    /**
     * The second factor's part of the compliance entry, present only when the erasure reached one.
     *
     * `encryption_scope_id` is what the subject-erasure reconciler anti-joins the `dek_keystore` tombstone
     * against, so a destroyed key without it is a divergence reported for ever. It is the factor's own random
     * scope, which names nothing about the person, so it may sit in `metadata`, the one column the anonymiser
     * below never rewrites.
     *
     * @return array<string, int|string>
     */
    private function secondFactorEvidence(IdentityErasureResult $identity): array
    {
        if (0 === $identity->totpFactorsDeleted) {
            return [];
        }

        $evidence = ['totp_factors_deleted' => $identity->totpFactorsDeleted];

        if (null !== $identity->erasedTotpScope) {
            $evidence['encryption_scope_id'] = $identity->erasedTotpScope;
        }

        return $evidence;
    }

    /**
     * The business log is the third place the subject's identifier is persisted, and the last one the chain
     * came to reach. Same pseudonym as both audit axes: one person, one anonymous identity, across every
     * table that held them.
     *
     * **It is the only link conditioned on the identity having been live, and the asymmetry is the point.**
     * Every other statement in the chain interrogates a column that holds nothing but person ids, so an
     * argument denoting a bank matches none of them and costs nothing. This one matches by VALUE across every
     * kind of aggregate — which is exactly what lets it reach an event carrying the id under a key nobody
     * enumerated, and equally what would let a mistyped argument rewrite an unrelated aggregate's whole
     * stream. That mistake is unrecoverable, because `docs/adr/audit-activity-log.md` D4 vetoes the mapping
     * table that could undo it, and unobservable, because the absent-id branch is decided by the caller after
     * this transaction has already committed. So the pass runs on the database's own evidence that the
     * argument denoted a person, never on the argument alone.
     *
     * The condition belongs here rather than in the statement: classifying identifiers as people is knowledge
     * owned by the context that owns people — the same assignment D4 makes for the trail's resource axis — and
     * pushing it into the shared module would be an inventory of aggregate types, which is the enumeration
     * `docs/adr/event-store-and-projections.md` D12 rejects and which the payload axis defeats anyway.
     */
    private function anonymiseBusinessLog(
        IdentityErasureResult $identity,
        SubjectPseudonymisation $pseudonymisation,
        ?string $organizationId,
    ): int {
        if (!$identity->identityErased) {
            return 0;
        }

        return $this->eventStoreSubjectAnonymiser->anonymise($pseudonymisation, $organizationId);
    }

    /**
     * The subject's sessions, purged BEFORE the business-log pass because a session is the one reference whose
     * in-flight writers append to that log. `RevokeSession` and a re-login's revocation in `StartSession` lock
     * the session row, then append a `SessionRevoked` naming its user in the same transaction. The purge locks
     * the subject's active rows first, so it waits for such a writer to commit; the pass after it is a fresh
     * statement under READ COMMITTED and therefore sees the event it would otherwise have missed. Run after the
     * pass, the purge would wait for the same commit and leave that event naming the person for ever. A writer
     * that reaches the row once the purge holds it waits until this transaction commits and then finds no row.
     *
     * The lock order is the one the other paths agree on: `identity_user` is already held here, and
     * recovery-secret redemption also takes it before `iam_session`. A session writer at most INSERTs into
     * `event_store` and `audit_log`, and an insert waits on no row lock the trail passes hold, so no cycle
     * closes through where the purge sits.
     *
     * Neither this table nor the membership has a physical foreign key, so nothing cascades when the identity
     * row goes; the membership's position is free and it runs last. The invitations are purged by the same
     * chain but placed by the lock order their table belongs to.
     *
     * @return array{sessions: ErasedRows, events: ErasedRows} sessions deleted and business-log rows anonymised
     */
    private function purgeSessionsThenBusinessLog(
        IdentityErasureResult $identity,
        SubjectPseudonymisation $pseudonymisation,
        ?string $organizationId,
    ): array {
        $this->purgeUserSessions->hold($pseudonymisation->subjectId);
        $sessions = ErasedRows::countedBy(
            fn (?string $of): int => $this->purgeUserSessions->purge($pseudonymisation->subjectId, $of),
            $organizationId,
        );

        return [
            'sessions' => $sessions,
            'events' => ErasedRows::countedBy(
                fn (?string $of): int => $this->anonymiseBusinessLog($identity, $pseudonymisation, $of),
                $organizationId,
            ),
        ];
    }

    /**
     * Counts of the acting organization's rows alone, which is who reads this entry, or of all of them when the
     * operator acts and the entry belongs to no organization. Plus the one identifier it is contractually required to
     * carry: the pseudonym the actor pass minted. `docs/adr/audit-activity-log.md` D4.1 makes it part of this event's
     * contract and builds a detectable integrity check on it — a row marked `actor_erased` whose pseudonym appears in
     * no compliance entry is a violation — so omitting it here left that check unsatisfiable for every erasure this
     * path fulfils, while the CLI sibling honoured it. It is not a second copy to erase: it is a fresh UUID with no
     * original behind it, which is exactly what D4 requires a pseudonym to be. The subject's real id is what stays out,
     * on both axes.
     */
    private function recordCombinedErasure(FulfilIdentityErasureResult $result, string $pseudonym): void
    {
        $this->auditLogger->log(self::ERASURE_ACTION, AuditLevel::SECURITY, null, [
            'affected_rows' => $result->anonymizedAuditRows,
            'anonymized_actor_id' => $pseudonym,
            'anonymized_resource_rows' => $result->anonymizedResourceRows,
            'anonymized_event_rows' => $result->anonymizedEventRows,
            'recovery_secrets_deleted' => $result->recoverySecretsDeleted,
            'reset_tokens_deleted' => $result->resetTokensDeleted,
            'sessions_deleted' => $result->sessionsDeleted,
            'memberships_deleted' => $result->membershipsDeleted,
            'invitations_deleted' => $result->invitationsDeleted,
            'context_references_erased' => $result->contextReferences->total(),
            'totp_factors_deleted' => $result->totpFactorsDeleted,
            'avatar_release_queued' => $result->avatarReleaseQueued,
            'owed_administrator_alerts_deleted' => $result->owedAdministratorAlertsDeleted,
        ]);
    }

    /**
     * Schedules the re-sweep under the same condition as the business-log pass, and for the same reason: the
     * re-sweep repeats that pass, which matches by value across every kind of aggregate, so it may only ever
     * be handed an id the database has just shown to denote a person. A subject with no live identity also
     * has no request in flight that loaded them, so there is nothing for a re-sweep to catch.
     *
     * Inside the transaction, so a rolled-back erasure schedules nothing and a committed one cannot lose its
     * re-sweep to a crash between the two.
     */
    private function scheduleResweep(IdentityErasureResult $identity, string $subjectId): void
    {
        if (!$identity->identityErased) {
            return;
        }

        $this->erasureResweeps->save(ErasureResweep::scheduleFor($subjectId));
    }

    private function refuseSelfErasure(string $subjectId): void
    {
        if ($this->actorContext->current()->isUser($subjectId)) {
            throw SelfErasureForbidden::forActor($subjectId);
        }
    }
}
