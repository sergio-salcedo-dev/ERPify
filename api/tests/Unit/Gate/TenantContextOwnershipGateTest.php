<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Gate;

use Erpify\Tests\Support\SourceMethods;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Static gate over who may choose the organization a unit of work acts for.
 *
 * The behavioural tests prove that each entry point takes it from the server: the admitted session row, an
 * operator's option checked against the installation, the stamp this application wrote. What they cannot see is a
 * SECOND site that puts one in context from somewhere else, a header or a request body, which is green under every
 * suite and hands one company's data to another. So the files that can choose are listed here, and a new one is
 * a review decision.
 *
 * It matches the NAME of the writable context, and of the stamp, rather than the call, for the reason
 * {@see CorrelationIdOwnershipGateTest} measured: a call has many spellings and a file cannot use the class
 * without naming it. A reader that needs only the answer depends on the port and is not on the list.
 *
 * **What a green does not prove:** that a listed file takes the value from where its line says; a
 * class name composed at runtime; or a stamp on an envelope written into the queue table by hand.
 *
 * @internal
 */
#[CoversNothing]
final class TenantContextOwnershipGateTest extends TestCase
{
    /** The files that name the writable context, and whether they open it. */
    private const array NAMES_THE_CONTEXT = [
        'Iam/Session/Infrastructure/Security/AdmittedTenantListener.php' => true,
        'Organization/Organization/Infrastructure/Cli/CommandTenantListener.php' => true,
        'Shared/Monitoring/Infrastructure/Sentry/SentryBeforeSend.php' => false,
        'Shared/Monitoring/Infrastructure/Sentry/SentryBeforeSendTransaction.php' => false,
        'Shared/Tenancy/Infrastructure/Dbal/RowSecurityOrganization.php' => false,
        'Shared/Tenancy/Infrastructure/Messenger/RefuseTenantlessDeliveryMiddleware.php' => false,
        'Shared/Tenancy/Infrastructure/Messenger/StampTenantMiddleware.php' => false,
        'Shared/Tenancy/Infrastructure/Messenger/TenantWorkerDeliveryListener.php' => true,
        'Shared/Tenancy/Infrastructure/Monolog/OrganizationIdProcessor.php' => false,
        'Shared/Tenancy/Infrastructure/ScopedTenantContext.php' => false,
        'Shared/Tenancy/Infrastructure/ScopedTenantOrganizationScope.php' => true,
    ];

    /**
     * The files that name the port which puts another organization in context for a block of work: the port, its
     * adapter, and each caller with the server's own row it takes the organization from.
     */
    private const array NAMES_THE_SCOPE = [
        'Backoffice/Bank/Infrastructure/Messenger/RefreshRealtimeOnBankChanged.php' => 'the event being told',
        'Documents/Document/Application/Erasure/DeleteErasedObjects.php' => 'the erased document it cleans up',
        'Documents/Document/Application/Erasure/ReleaseErasedDerivatives.php' => 'the erased document it releases',
        'Documents/Document/Application/Erasure/ReplayErasure.php' => 'the row that holds the scope of a ledger entry',
        'Documents/Document/Application/Erasure/SweepOrphanDerivatives.php' => 'the image whose origin it releases',
        'Documents/Document/Application/Scanning/ExpireScanLeases.php' => 'the document whose lease lapsed',
        'Documents/Document/Application/Scanning/ScanDueDocuments.php' => 'the document that is due',
        'Documents/Document/Application/Scanning/SweepCappedDocuments.php' => 'the document that spent its attempts',
        'Documents/Document/Application/Upload/PruneCommittedIntents.php' => 'the committed upload intents it deletes',
        'Documents/Document/Application/Upload/ReapUploadIntents.php' => 'the upload intent it ends',
        'Documents/Document/Application/Upload/RollForwardPromotions.php' => 'the document it promotes',
        'Iam/Identity/Application/DeliverOwedAdministratorAlerts.php' => 'the organization the owed alert names',
        'Iam/Identity/Application/RecordIdentityAudit.php' => 'the only membership of the person the row is about',
        'Iam/Identity/Application/ResweepErasedSubjects.php' => 'the scheduled re-sweep of somebody who left it',
        'Iam/Identity/Application/SecureAccount.php' => 'each membership of the person the operator named',
        'Iam/Invitation/Application/AcceptInvitation.php' => 'the invitation the link names',
        'Organization/Organization/Application/ProvisionOrganization.php' => 'the organization it has just created',
        'Shared/Tenancy/Application/OrganizationScope.php' => 'the port',
        'Shared/Tenancy/Infrastructure/ScopedTenantOrganizationScope.php' => 'its adapter',
    ];

    /** The files that name the stamp: its class, the middleware that writes it and the listener that reads it. */
    private const array NAMES_THE_STAMP = [
        'Shared/Tenancy/Infrastructure/Messenger/StampTenantMiddleware.php',
        'Shared/Tenancy/Infrastructure/Messenger/TenantStamp.php',
        'Shared/Tenancy/Infrastructure/Messenger/TenantWorkerDeliveryListener.php',
    ];

    /**
     * The methods that may run a statement on the rows of an organization the unit of work does not act for. The
     * read model's `total()` is not one: it answers for whoever is in context, so the policy can contradict it. A class
     * that holds `EachOrganization` is listed by its constructor as well as by the methods that use it.
     */
    private const array ACTS_FOR_A_NAMED_ORGANIZATION = [
        'Backoffice/Bank/Infrastructure/Projection/DbalBankCountReadModel.php' => ['execute'],
        'Documents/Document/Infrastructure/Persistence/Doctrine/DoctrineDocumentCustodyRepository.php' => [
            '__construct',
            'anonymiseActor',
        ],
        'Documents/Document/Infrastructure/Persistence/Doctrine/DoctrineDocumentRepository.php' => [
            '__construct',
            'anonymiseUploader',
        ],
        'Documents/Document/Infrastructure/Persistence/Doctrine/DoctrineUploadIntentRepository.php' => [
            '__construct',
            'liveStreams',
            'anonymiseActor',
        ],
        'Iam/Invitation/Infrastructure/Persistence/Doctrine/DoctrineInvitationRepository.php' => [
            '__construct',
            'pendingAddressShownAnywhereBy',
            'deleteAllForInvitedUser',
            'deleteEveryPendingTo',
        ],
        'Iam/Session/Infrastructure/Persistence/Doctrine/DbalOrganizationSessions.php' => ['revokeActiveIn'],
        'Iam/Session/Infrastructure/Persistence/Doctrine/DoctrineSessionRepository.php' => [
            'save',
            'lockActiveById',
            'inEachOrganizationOf',
        ],
        'Organization/Membership/Infrastructure/Persistence/Doctrine/DoctrineMembershipRepository.php' => [
            'save',
            'deleteAllForUser',
        ],
        'Shared/Tenancy/Infrastructure/Dbal/EachOrganization.php' => ['sum'],
        'Shared/Tenancy/Infrastructure/Dbal/RowSecurityOrganization.php' => ['actingFor'],
    ];

    /**
     * The methods that may write the row of nobody, with whose row it is. Each writes that row and nothing else.
     */
    private const array ACTS_FOR_NOBODY = [
        'Shared/Images/Infrastructure/Persistence/Doctrine/DoctrineImageRepository.php::save' => "a person's image, "
            . 'which no organization they work in owns',
        'Shared/Tenancy/Infrastructure/Dbal/RowSecurityOrganization.php::actingForNobody' => 'the method itself',
    ];

    /**
     * The methods that may read a row by what its caller has proven, whichever organization it belongs to. Where the
     * key of each comes from is {@see CALLS_A_READ_BY_A_PROVEN_KEY}.
     */
    private const array READS_BY_A_PROVEN_KEY = [
        'Iam/Invitation/Infrastructure/Persistence/Doctrine/DoctrineInvitationRepository.php' => [
            'findByIdFresh',
            'organizationsThatInvited',
        ],
        'Iam/Session/Infrastructure/Persistence/Doctrine/DbalOrganizationSessions.php' => ['lastOpenedBy'],
        'Iam/Session/Infrastructure/Persistence/Doctrine/DoctrineSessionRepository.php' => [
            'findActiveById',
            'lockActiveById',
            'findByUserId',
            'organizationsOf',
        ],
        'Organization/Membership/Infrastructure/Persistence/Doctrine/DbalPersonMemberships.php' => ['of'],
        'Organization/Membership/Infrastructure/Persistence/Doctrine/DoctrineMembershipRepository.php' => [
            'standingsOf',
            'organizationsOf',
        ],
        'Shared/Event/Infrastructure/Persistence/DbalEventStore.php' => ['append'],
        'Shared/Images/Infrastructure/Persistence/Doctrine/DoctrineImageRepository.php' => ['findOfNobody'],
        'Shared/Tenancy/Infrastructure/Dbal/RowSecurityOrganization.php' => ['provenBy'],
    ];

    /**
     * The methods of each port that find their rows by a key nobody compared with an organization, the ones that go on
     * to write in each organization they found included.
     */
    private const array FINDS_BY_A_PROVEN_KEY = [
        'CanonicalImageFinder' => ['findOfNobody'],
        'FindMembershipStanding' => ['in', 'allOf'],
        'ImageRepository' => ['findOfNobody'],
        'InvitationRepository' => ['findByIdFresh', 'deleteAllForInvitedUser'],
        'MembershipRepository' => ['standingsOf', 'deleteAllForUser'],
        'OrganizationSessions' => ['lastOpenedBy'],
        'OrganizationsLastOpened' => ['by'],
        'PersonMemberships' => ['of'],
        'SessionRepository' => [
            'findActiveById',
            'lockActiveById',
            'findByUserId',
            'lockActiveForUser',
            'revokeOthersForUser',
            'revokeAllForUser',
            'deleteAllForUser',
        ],
    ];

    private const string THE_ERASED = 'the subject of an erasure, asked for among the people of the organization in '
        . 'context by the route, and named by the operator on the console';

    private const string THE_CALLER = 'the person of the admitted session';

    /**
     * Each caller of those methods, with where the key it hands over comes from. An id in the path, the query or the
     * body of a request is none of these until something compared it with the organization in context.
     */
    private const array CALLS_A_READ_BY_A_PROVEN_KEY = [
        'Iam/Identity/Application/AlertAdministratorsOfLockouts.php' => 'the locked account the sweep read',
        'Iam/Identity/Application/AlertedOrganizations.php' => 'the account the owed alert names',
        'Iam/Identity/Application/ChooseSignInOrganization.php' => 'whoever just signed in',
        'Iam/Identity/Application/RecordIdentityAudit.php' => 'the person the row is about, found by its caller',
        'Iam/Identity/Application/ResetSecondFactor.php' => 'the account the reset holds, asked for among the people '
            . 'of the organization in context by the route, and named by the operator on the console',
        'Iam/Identity/Application/SecureAccount.php' => 'the account the act holds, named by the operator',
        'Iam/Identity/Application/SwitchOrganization.php' => self::THE_CALLER,
        'Iam/Identity/Infrastructure/Cli/EraseIdentitySubjectCommand.php' => 'the person the operator named, answered '
            . 'to the operator',
        'Iam/Identity/Infrastructure/Controller/UserAvatarGetController.php' => 'the row of a person already found '
            . 'among the people of the organization in context',
        'Iam/Identity/Infrastructure/Http/ActiveSessionViewFactory.php' => self::THE_CALLER,
        'Iam/Identity/Infrastructure/Persistence/Doctrine/DbalSessionSubjectLock.php' => 'whoever is signing in',
        'Iam/Identity/Infrastructure/Security/ActiveMembershipListener.php' => self::THE_CALLER,
        'Iam/Identity/Infrastructure/Security/SuspendedMemberLoginRefusalListener.php' => 'the person the identity '
            . 'row of the address names; only whether they may sign in, and as the answer a wrong password gets',
        'Iam/Invitation/Application/AcceptInvitation.php' => 'the link of a mail; its secret is verified after, and '
            . 'until then the answer is one refusal',
        'Iam/Invitation/Application/PurgeUserInvitations.php' => self::THE_ERASED,
        'Iam/Invitation/Infrastructure/Mail/CurrentTokenInvitationEmailSender.php' => 'the link this request minted',
        'Iam/Session/Application/EvictOtherSessions.php' => self::THE_CALLER,
        'Iam/Session/Application/MoveSessionToOrganization.php' => 'the session of the cookie',
        'Iam/Session/Application/OrganizationsLastOpened.php' => 'its own callers, listed here',
        'Iam/Session/Application/PurgeUserSessions.php' => self::THE_ERASED,
        'Iam/Session/Application/RevokeAllSessions.php' => 'the person whose credential or status an act changed, once '
            . 'the act reached them',
        'Iam/Session/Application/RevokeOtherSessions.php' => self::THE_CALLER,
        'Iam/Session/Application/RevokeSession.php' => 'the session of the cookie',
        'Iam/Session/Application/StartSession.php' => 'the session of the cookie the sign-in replaces',
        'Iam/Session/Infrastructure/Controller/MySessionsController.php' => self::THE_CALLER,
        'Iam/Session/Infrastructure/Security/AdmittedSessionProvider.php' => 'the session of the cookie',
        'Iam/Session/Infrastructure/Security/SessionAdmissionGate.php' => 'the session of the cookie',
        'Organization/Membership/Application/FindMembershipStanding.php' => 'its own callers, listed here',
        'Organization/Membership/Application/GrantMembership.php' => 'whoever accepted an invitation and holds the '
            . 'credential of the account, or an account the operator named; the answer is only that it is a '
            . 'member of the organization already',
        'Organization/Membership/Application/OrganizationAdministrators.php' => 'an account an act holds; the answer '
            . 'is only whether it administers something',
        'Organization/Membership/Application/OrganizationMembers.php' => 'an account an act holds; the answer is only '
            . 'whether another organization has it',
        'Organization/Membership/Application/PurgeUserMembership.php' => self::THE_ERASED,
        'Shared/Images/Application/CanonicalImageFinder.php' => 'its own callers, listed here',
    ];

    /**
     * The methods that may reach the rows of the audit trail and of the event log that name a person, whoever those
     * rows belong to. They are the steps of an erasure of that person, and another is a way past the policies of both
     * tables.
     */
    private const array REACHES_THE_ROWS_OF_A_PERSON = [
        'Shared/Audit/Infrastructure/Persistence/DbalAuditActorAnonymiser.php' => ['trailOf', 'anonymise'],
        'Shared/Audit/Infrastructure/Persistence/DbalAuditResourceAnonymiser.php' => ['anonymise'],
        'Shared/Audit/Infrastructure/Persistence/DbalAuditSubjectRowLock.php' => ['lock'],
        'Shared/Event/Infrastructure/Persistence/DbalEventStoreSubjectAnonymiser.php' => ['anonymise'],
        'Shared/Tenancy/Infrastructure/Dbal/RowSecurityOrganization.php' => ['reachingRowsNaming'],
    ];

    #[Test]
    public function onlyReviewedFilesNameTheWritableContextAndOnlyTheEntryPointsOpenIt(): void
    {
        $found = [];

        foreach (SourceMethods::code() as $file => $code) {
            if (1 === \preg_match('/\bScopedTenantContext\b/', $code)) {
                $found[$file] = 1 === \preg_match('/->\s*enter\s*\(/', $code);
            }
        }

        \ksort($found);

        $this->assertSame(self::NAMES_THE_CONTEXT, $found, 'The files able to choose, or choosing, the '
            . 'organization in context have changed. Code that only needs the answer depends on TenantContext; one '
            . 'that opens it decides whose data the rest of the unit of work acts on.');
    }

    #[Test]
    public function onlyReviewedFilesNameTheStamp(): void
    {
        $found = [];

        foreach (SourceMethods::code() as $file => $code) {
            if (1 === \preg_match('/\bTenantStamp\b/', $code)) {
                $found[] = $file;
            }
        }

        \sort($found);

        $this->assertSame(self::NAMES_THE_STAMP, $found, 'A delivery acts for the organization its envelope '
            . 'names, so a file that can stamp one can choose it.');
    }

    #[Test]
    public function onlyReviewedFilesPutAnotherOrganizationInContext(): void
    {
        $found = [];

        foreach (SourceMethods::code() as $file => $code) {
            if (1 === \preg_match('/\b(?:ScopedTenant)?OrganizationScope\b/', $code)) {
                $found[] = $file;
            }
        }

        \sort($found);

        $this->assertSame(\array_keys(self::NAMES_THE_SCOPE), $found, 'A caller of OrganizationScope chooses whose '
            . 'data the work inside acts on. Its line says which row the organization is read from, and a value a '
            . 'client sent is never one.');
    }

    #[Test]
    public function onlyReviewedMethodsActForAnOrganizationTheyName(): void
    {
        $this->assertSame(
            self::ACTS_FOR_A_NAMED_ORGANIZATION,
            SourceMethods::matching('/\bactingFor\b|\bEachOrganization\s+\$|\$this->eachOrganization\b/'),
            'The policies of the database believe whatever organization RowSecurityOrganization names, so a method '
            . 'that names one reads and writes its rows whoever the unit of work acts for.',
        );
    }

    #[Test]
    public function onlyReviewedMethodsWriteARowOfNobody(): void
    {
        $found = [];

        foreach (SourceMethods::matching('/\bactingForNobody\b/') as $file => $methods) {
            foreach ($methods as $method) {
                $found[] = $file . '::' . $method;
            }
        }

        $this->assertSame(\array_keys(self::ACTS_FOR_NOBODY), $found, 'Inside that call every row of an '
            . 'organization is out of reach, and most tables answer an UPDATE of one by changing none.');
    }

    #[Test]
    public function onlyReviewedMethodsReadByAProvenKey(): void
    {
        $found = SourceMethods::matching('/\bprovenBy\b/');

        $this->assertSame(self::READS_BY_A_PROVEN_KEY, $found, 'The policies of the database show the row of that '
            . 'key whoever the unit of work acts for, so a method that names one has to be handed something its '
            . 'caller has proven.');
    }

    /**
     * The repository a method is pinned in takes whatever key it is handed, so what decides is who hands it. A file
     * that names the port and calls one of those methods is a caller, whatever it calls the property.
     */
    #[Test]
    public function onlyReviewedCallersHandOverAProvenKey(): void
    {
        $found = [];

        foreach (SourceMethods::code() as $file => $code) {
            if ($this->handsOverAProvenKey($code)) {
                $found[] = $file;
            }
        }

        \sort($found);

        $this->assertSame(\array_keys(self::CALLS_A_READ_BY_A_PROVEN_KEY), $found, 'These reads show a row whoever it '
            . 'belongs to. A caller says where its key comes from, and one with an id somebody sent asks '
            . 'MembershipRepository::includes(), which compares the organization too.');
    }

    #[Test]
    public function aCallerIsSeenByThePortItNamesAndTheMethodItCalls(): void
    {
        $caller = 'private MembershipRepository $m; function f(string $id) { return $this->m%sstandingsOf($id); }';

        $this->assertTrue($this->handsOverAProvenKey(\sprintf($caller, '->')));
        $this->assertTrue($this->handsOverAProvenKey(\sprintf($caller, "\n    ?->")));
        $this->assertFalse($this->handsOverAProvenKey(\str_replace('Membership', 'Preferences', $caller)));
        $this->assertFalse($this->handsOverAProvenKey(\str_replace('standingsOf', 'includes', $caller)));
    }

    private function handsOverAProvenKey(string $code): bool
    {
        foreach (self::FINDS_BY_A_PROVEN_KEY as $port => $methods) {
            $calls = \sprintf('/->\s*(?:%s)\s*\(/', \implode('|', $methods));

            if (1 === \preg_match(\sprintf('/\b%s\b/', $port), $code) && 1 === \preg_match($calls, $code)) {
                return true;
            }
        }

        return false;
    }

    #[Test]
    public function onlyTheErasureOfAPersonReachesTheirRowsInEveryOrganization(): void
    {
        $this->assertSame(
            self::REACHES_THE_ROWS_OF_A_PERSON,
            SourceMethods::matching('/\breachingRowsNaming\b/'),
            'The '
            . 'policies of audit_log and event_store open the rows that name whoever this is given, in every '
            . 'organization, for reading '
            . 'and for rewriting. A request that lists or shows the trail never needs it.',
        );
    }
}
