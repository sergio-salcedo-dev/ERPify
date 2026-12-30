<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Iam\Identity;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Erpify\Iam\Identity\Application\AccountActPolicy;
use Erpify\Iam\Identity\Application\ErasedRows;
use Erpify\Iam\Identity\Application\ErasedSubjectReferences;
use Erpify\Iam\Identity\Application\EraseSubjectReferences;
use Erpify\Iam\Identity\Application\FulfilIdentityErasure;
use Erpify\Iam\Identity\Application\IrreversibleActLimits;
use Erpify\Iam\Identity\Application\LeaveOrganization;
use Erpify\Iam\Identity\Application\ReconcileErasedSubjectReferences;
use Erpify\Iam\Identity\Application\ReconcilePeopleOfOrganizations;
use Erpify\Iam\Identity\Application\RemoveFromOrganization;
use Erpify\Iam\Identity\Domain\Exception\AdministratorRemovalRequiresDemotion;
use Erpify\Iam\Identity\Domain\Exception\RemovalTimedOut;
use Erpify\Iam\Identity\Domain\Exception\SelfRemovalForbidden;
use Erpify\Iam\Identity\Domain\HashedPassword;
use Erpify\Iam\Identity\Domain\Repository\ErasureResweepRepository;
use Erpify\Iam\Identity\Infrastructure\Controller\UserRemoveController;
use Erpify\Iam\Invitation\Application\AcceptanceProof;
use Erpify\Iam\Invitation\Application\AcceptInvitation;
use Erpify\Iam\Invitation\Application\PurgeUserInvitations;
use Erpify\Iam\Invitation\Infrastructure\Persistence\Doctrine\DoctrineInvitationRepository;
use Erpify\Iam\Session\Application\PurgeUserSessions;
use Erpify\Iam\Session\Domain\Entity\Session;
use Erpify\Iam\Session\Domain\Repository\SessionRepository;
use Erpify\Shared\Access\Domain\Role;
use Erpify\Shared\Audit\Infrastructure\Persistence\DbalAuditSubjectRowLock;
use Erpify\Shared\Audit\Infrastructure\Persistence\OrderedAuditSubjectTrailErasure;
use Erpify\Shared\Clock\Domain\Clock;
use Erpify\Shared\Persistence\Application\TimeBound;
use Erpify\Shared\Persistence\Application\TimeBoundTransaction;
use Erpify\Shared\Persistence\Application\TransactionManager;
use Erpify\Shared\Persistence\Infrastructure\TimeBound\DbalTimeBoundTransaction;
use Erpify\Shared\Persistence\Infrastructure\TimeBound\StatementDeadline;
use Erpify\Shared\Tenancy\Application\OrganizationScope;
use Erpify\Shared\Tenancy\Infrastructure\ScopedTenantContext;
use Erpify\Shared\Uuid\Domain\Uuid;
use Erpify\Tests\Double\Tenancy\FixedTenantContext;
use Erpify\Tests\Functional\AuthenticatesFunctionalRequests;
use Erpify\Tests\Functional\ResolvesContainerServices;
use Erpify\Tests\Support\Database\OwnerConnection;
use Override;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Request;

/**
 * An administrator of one organization removes a person from it, over the real route: what of them leaves its rows, and
 * what of another organization's and of the person's own stays as it was, column by column.
 *
 * @internal
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 * @SuppressWarnings("PHPMD.TooManyMethods") those cases and what they share
 * @SuppressWarnings("PHPMD.TooManyPublicMethods") one case for each thing the act keeps, ends or refuses
 * @SuppressWarnings("PHPMD.ExcessiveClassLength") the same
 */
#[CoversClass(RemoveFromOrganization::class)]
#[CoversClass(UserRemoveController::class)]
#[CoversClass(LeaveOrganization::class)]
#[CoversClass(EraseSubjectReferences::class)]
#[CoversClass(FulfilIdentityErasure::class)]
#[CoversClass(ErasedSubjectReferences::class)]
#[CoversClass(ErasedRows::class)]
#[CoversClass(SelfRemovalForbidden::class)]
#[CoversClass(AdministratorRemovalRequiresDemotion::class)]
#[CoversClass(RemovalTimedOut::class)]
#[CoversClass(IrreversibleActLimits::class)]
#[CoversClass(OrderedAuditSubjectTrailErasure::class)]
#[CoversClass(DbalAuditSubjectRowLock::class)]
#[CoversClass(PurgeUserInvitations::class)]
#[CoversClass(PurgeUserSessions::class)]
#[CoversClass(DoctrineInvitationRepository::class)]
#[CoversClass(AccountActPolicy::class)]
final class RemoveFromOrganizationFunctionalTest extends WebTestCase
{
    use AuthenticatesFunctionalRequests;
    use PlantsRowsNamingAPerson;
    use ResolvesContainerServices;

    private const string FIRST = FixedTenantContext::ORGANIZATION_ID;

    private const string SECOND = FixedTenantContext::OTHER_ORGANIZATION_ID;

    private KernelBrowser $client;

    private Connection $connection;

    private string $person;

    #[Override]
    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->client->disableReboot();
        $this->connection = $this->service(EntityManagerInterface::class)->getConnection();
        $this->emptyPeople();
        $this->authenticateAdminClient($this->client);
        $this->person = Uuid::generate();
        $this->plantAccount($this->person);
        $this->join($this->person, self::FIRST, Role::VIEWER);
    }

    protected function tearDown(): void
    {
        $this->emptyPeople();
        parent::tearDown();
    }

    #[Test]
    public function theirRowsHereStopNamingThemAndTheRestStaysAsItWas(): void
    {
        $this->join($this->person, self::SECOND, Role::ADMIN);
        $this->plantSecondFactor($this->person);
        $before = $this->rowsOutside(self::FIRST);
        $this->assertCount(1, $before['identity_totp_factor'] ?? []);
        $this->assertNotSame([], $this->tablesNaming($this->person, self::FIRST));

        $this->remove($this->person);

        self::assertResponseStatusCodeSame(204);
        $this->assertSame([], $this->tablesNaming($this->person, self::FIRST));
        $this->assertSame($before, $this->rowsOutside(self::FIRST));
        $this->assertFalse($this->service(ReconcilePeopleOfOrganizations::class)->strays()->found());
        $this->assertTrue($this->service(ReconcileErasedSubjectReferences::class)->unreconciledReferences()->isEmpty());
    }

    #[Test]
    public function theEvidenceOfTheOrganizationCountsItsOwnRowsAlone(): void
    {
        $this->join($this->person, self::SECOND, Role::VIEWER);

        $this->remove($this->person);

        $evidence = $this->soleEvidence();
        $this->assertSame(self::FIRST, $evidence['organization_id']);
        $this->assertSame(
            ['memberships_deleted' => 1, 'sessions_deleted' => 1, 'invitations_deleted' => 1, 'affected_rows' => 1],
            $evidence['counts'],
        );
    }

    #[Test]
    public function whoIsLeftInNoOrganizationLosesTheAccountInTheSameAct(): void
    {
        $this->remove($this->person);

        self::assertResponseStatusCodeSame(204);
        $this->assertSame('', (string) $this->client->getResponse()->getContent());
        $this->assertSame([], $this->tablesNaming($this->person, null));
        $this->assertSame(
            0,
            $this->owner()->fetchOne('SELECT COUNT(*) FROM identity_user WHERE id = ?', [$this->person]),
        );
        $this->assertSame(
            1,
            $this->owner()->fetchOne("SELECT COUNT(*) FROM audit_log WHERE action = 'GDPR_SUBJECT_ERASED'"),
        );
    }

    /** What is left of an organization they are not a member of is not told to the one that acts. */
    #[Test]
    public function theCountsOfAnErasedAccountLeaveOutTheRowsOfAnotherOrganization(): void
    {
        $this->seatOrganization(self::SECOND);
        $this->plantInvitation($this->person, self::SECOND);
        $this->plantAuditRow($this->person, self::SECOND);

        $this->remove($this->person);

        self::assertResponseStatusCodeSame(204);
        $this->assertSame(
            ['memberships_deleted' => 1, 'sessions_deleted' => 1, 'invitations_deleted' => 1, 'affected_rows' => 1],
            $this->soleEvidence()['counts'],
        );
        $this->assertStringNotContainsString(
            self::SECOND,
            \json_encode($this->ofOrganization('audit_log', self::FIRST), JSON_THROW_ON_ERROR),
        );
    }

    #[Test]
    public function theAnswerIsTheSameWhetherOrNotTheAccountWent(): void
    {
        $elsewhere = Uuid::generate();
        $this->plantAccount($elsewhere);
        $this->join($elsewhere, self::FIRST, Role::VIEWER);
        $this->join($elsewhere, self::SECOND, Role::VIEWER);

        $answers = [];

        foreach ([$this->person, $elsewhere] as $personId) {
            $this->remove($personId);
            $response = $this->client->getResponse();
            $response->headers->remove('Date');
            $answers[] = [$response->getStatusCode(), $response->getContent(), $response->headers->keys()];
        }

        $this->assertSame($answers[0], $answers[1]);
    }

    #[Test]
    #[DataProvider('provideNobodyOfThisOrganizationIsAnAbsentOneCases')]
    public function nobodyOfThisOrganizationIsAnAbsentOne(bool $existsElsewhere): void
    {
        $stranger = Uuid::generate();

        if ($existsElsewhere) {
            $this->plantAccount($stranger);
            $this->join($stranger, self::SECOND, Role::ADMIN);
        }

        $before = $this->rowsOutside(null);
        $this->remove($stranger);

        self::assertResponseStatusCodeSame(404);
        $this->assertStringContainsString('"user-not-found"', (string) $this->client->getResponse()->getContent());
        $this->assertSame($before, $this->rowsOutside(null));
    }

    /** @return iterable<string, array{bool}> */
    public static function provideNobodyOfThisOrganizationIsAnAbsentOneCases(): iterable
    {
        yield 'a person of another organization' => [true];
        yield 'an id nobody has' => [false];
    }

    /** Another organization holds the row of a person of its own, and a request about them from here holds nothing. */
    #[Test]
    public function somebodyOfAnotherOrganizationIsAnAbsentOneAtOnce(): void
    {
        $stranger = Uuid::generate();
        $this->plantAccount($stranger);
        $this->join($stranger, self::SECOND, Role::VIEWER);
        $holder = OwnerConnection::openBeside($this->connection);
        $holder->beginTransaction();
        $holder->fetchOne('SELECT id FROM identity_user WHERE id = ? FOR UPDATE', [$stranger]);

        try {
            $this->remove($stranger);
        } finally {
            $holder->rollBack();
            $holder->close();
        }

        self::assertResponseStatusCodeSame(404);
        $this->assertStringContainsString('"user-not-found"', (string) $this->client->getResponse()->getContent());
    }

    /** The session was admitted and the caller stopped administering meanwhile: that is all they are told. */
    #[Test]
    public function whoeverNoLongerAdministersLearnsNothingOfAnId(): void
    {
        $caller = $this->owner()->fetchOne("SELECT user_id FROM membership WHERE roles::jsonb @> '[\"ADMIN\"]'");
        $this->assertIsString($caller);
        $this->owner()->executeStatement("UPDATE identity_user SET status = 'REVOKED' WHERE id = ?", [$caller]);
        $this->reseatSessionFromStoredIdentity($this->client, $caller);

        $this->remove(Uuid::generate());

        self::assertResponseStatusCodeSame(403);
        $this->assertStringContainsString(
            '"administration-no-longer-held"',
            (string) $this->client->getResponse()->getContent(),
        );
    }

    #[Test]
    public function anAdministratorHereIsRefusedAndOneOfAnotherOrganizationIsNot(): void
    {
        $this->join($this->person, self::SECOND, Role::ADMIN);
        $peer = Uuid::generate();
        $this->plantAccount($peer);
        $this->join($peer, self::FIRST, Role::ADMIN);

        $this->remove($peer);
        self::assertResponseStatusCodeSame(409);
        $this->assertStringContainsString(
            '"administrator-removal-requires-demotion"',
            (string) $this->client->getResponse()->getContent(),
        );

        $this->remove($this->person);
        self::assertResponseStatusCodeSame(204);
    }

    #[Test]
    public function nobodyRemovesThemselves(): void
    {
        $administrator = $this->owner()->fetchOne(
            "SELECT user_id FROM membership WHERE organization_id = ? AND roles::text LIKE '%ADMIN%'",
            [self::FIRST],
        );
        $this->assertIsString($administrator);

        $this->remove($administrator);

        self::assertResponseStatusCodeSame(409);
        $this->assertStringContainsString(
            '"self-removal-forbidden"',
            (string) $this->client->getResponse()->getContent(),
        );
    }

    #[Test]
    public function aWrongPasswordRemovesNobody(): void
    {
        $before = $this->rowsOutside(null, ['audit_log', 'event_store']);

        $this->remove($this->person, 'not-the-password');

        self::assertResponseStatusCodeSame(403);
        $this->assertStringContainsString(
            '"invalid-current-password"',
            (string) $this->client->getResponse()->getContent(),
        );
        $this->assertSame($before, $this->rowsOutside(null, ['audit_log', 'event_store']));
    }

    /** Somebody else holds the person's row for longer than a request waits. */
    #[Test]
    public function aRemovalThatRunsOutOfTimeChangesNothingAndSaysWhatToDo(): void
    {
        $before = $this->rowsOutside(null, ['audit_log', 'event_store']);
        $holder = OwnerConnection::openBeside($this->connection);
        $holder->beginTransaction();
        $holder->fetchOne('SELECT id FROM identity_user WHERE id = ? FOR UPDATE', [$this->person]);

        try {
            $this->remove($this->person);
        } finally {
            $holder->rollBack();
            $holder->close();
        }

        self::assertResponseStatusCodeSame(503);
        $this->assertStringContainsString('"removal-timed-out"', (string) $this->client->getResponse()->getContent());
        $this->assertSame($before, $this->rowsOutside(null, ['audit_log', 'event_store']));

        $this->remove($this->person);
        self::assertResponseStatusCodeSame(204);
    }

    /** However short each wait and each statement is, what is bound is the whole act. */
    #[Test]
    public function aRemovalWhoseStatementsAddUpToMoreThanItHasChangesNothing(): void
    {
        $real = new DbalTimeBoundTransaction(
            $this->service(StatementDeadline::class),
            $this->service(TransactionManager::class),
        );
        $asked = [];
        $hurried = $this->createStub(TimeBoundTransaction::class);
        $hurried->method('run')->willReturnCallback(
            static function (TimeBound $bound, callable $work) use ($real, &$asked): mixed {
                $asked[] = $bound;

                return $real->run(new TimeBound($bound->lockMilliseconds, $bound->statementMilliseconds, 3), $work);
            },
        );
        self::getContainer()->set(TimeBoundTransaction::class, $hurried);
        $before = $this->rowsOutside(null, ['audit_log', 'event_store']);

        $this->remove($this->person);

        self::assertResponseStatusCodeSame(503);
        $this->assertStringContainsString('"removal-timed-out"', (string) $this->client->getResponse()->getContent());
        $this->assertCount(1, $asked);
        $this->assertSame(20_000, $asked[0]->wholeMilliseconds);
        $this->assertSame($before, $this->rowsOutside(null, ['audit_log', 'event_store']));
    }

    /** It is to an address and names nobody, so it is that organization's: whoever has the address may still accept it. */
    #[Test]
    public function anInvitationThatWaitsElsewhereOutlivesTheAccountAndLetsSomebodyNewIn(): void
    {
        $this->seatOrganization(self::SECOND);
        $token = $this->plantPendingInvitation($this->addressOf($this->person), self::SECOND);

        $this->remove($this->person);

        self::assertResponseStatusCodeSame(204);
        $this->assertSame([], $this->tablesNaming($this->person, null));
        $this->assertSame([self::SECOND], $this->organizationsWaitingFor($this->addressOf($this->person)));
        $this->assertSame(1, $this->soleEvidence()['counts']['invitations_deleted'] ?? null);

        $this->service(AcceptInvitation::class)->accept($token, AcceptanceProof::withNewPassword(
            static fn (): HashedPassword => HashedPassword::fromHash('a-hash'),
        ));

        $this->assertSame([], $this->tablesNaming($this->person, null));
        $admitted = $this->owner()->fetchOne(
            'SELECT u.id FROM identity_user u JOIN membership m ON m.user_id = u.id '
            . 'WHERE u.email = ? AND m.organization_id = ?',
            [$this->addressOf($this->person), self::SECOND],
        );
        $this->assertIsString($admitted);
        $this->assertNotSame($this->person, $admitted);
    }

    /** One of this organization that waits for whoever it removes would let them back in. */
    #[Test]
    #[DataProvider('provideAnInvitationThatWaitsHereGoesWithThemCases')]
    public function anInvitationThatWaitsHereGoesWithThem(bool $alsoElsewhere): void
    {
        $this->seatOrganization(self::SECOND);

        if ($alsoElsewhere) {
            $this->join($this->person, self::SECOND, Role::VIEWER);
        }

        $this->plantPendingInvitation($this->addressOf($this->person), self::FIRST);
        $this->plantPendingInvitation($this->addressOf($this->person), self::SECOND);

        $this->remove($this->person);

        self::assertResponseStatusCodeSame(204);
        $this->assertSame([self::SECOND], $this->organizationsWaitingFor($this->addressOf($this->person)));
        $this->assertSame(2, $this->soleEvidence()['counts']['invitations_deleted'] ?? null);
    }

    /** @return iterable<string, array{bool}> */
    public static function provideAnInvitationThatWaitsHereGoesWithThemCases(): iterable
    {
        yield 'who keeps the account' => [true];
        yield 'whose account goes' => [false];
    }

    /** The register shows a pending row by an id that is nobody's: withdrawing the invitation is the act for it. */
    #[Test]
    public function aPendingRowOfTheRegisterIsNobodyToRemove(): void
    {
        $this->plantPendingInvitation('invited@erpify.test', self::FIRST);
        $shownBy = $this->owner()->fetchOne("SELECT invited_user_id FROM iam_invitation WHERE status = 'SENT'");
        $this->assertIsString($shownBy);

        $this->remove($shownBy);

        self::assertResponseStatusCodeSame(404);
        $this->assertSame([self::FIRST], $this->organizationsWaitingFor('invited@erpify.test'));
    }

    /**
     * The re-sweep is scheduled last, when every pass has already written: whatever fails there undoes all of it.
     */
    #[Test]
    #[DataProvider('provideAFailureAfterEveryPassUndoesTheWholeActCases')]
    public function aFailureAfterEveryPassUndoesTheWholeAct(bool $alsoElsewhere, bool $asTheOperator): void
    {
        if ($alsoElsewhere) {
            $this->join($this->person, self::SECOND, Role::VIEWER);
        }

        $failing = $this->createMock(ErasureResweepRepository::class);
        $failing->expects($this->once())->method('save')->willReturnCallback(
            function (): never {
                // What the act has done by now, as its own connection sees it.
                $this->assertSame(0, $this->connection->fetchOne(
                    'SELECT COUNT(*) FROM audit_log WHERE actor_id = ?',
                    [$this->person],
                ));

                throw new RuntimeException('after every write');
            },
        );
        self::getContainer()->set(ErasureResweepRepository::class, $failing);
        $before = $this->rowsOutside(null);

        $asTheOperator ? $this->assertFailsAsTheOperator() : $this->assertFailsOverTheRoute();

        $this->assertSame($before, $this->rowsOutside(null));
    }

    /** @return iterable<string, array{bool, bool}> */
    public static function provideAFailureAfterEveryPassUndoesTheWholeActCases(): iterable
    {
        yield 'leaving one of two, over the route' => [true, false];
        yield 'the end of the account, over the route' => [false, false];
        yield 'leaving one of two, as the operator' => [true, true];
        yield 'the end of the account, as the operator' => [false, true];
    }

    /** Whoever works on the person's rows of the other organization is not waited for, and does not wait. */
    #[Test]
    public function theirRowsOfAnotherOrganizationAreNotHeld(): void
    {
        $this->join($this->person, self::SECOND, Role::VIEWER);
        $holder = OwnerConnection::openBeside($this->connection);
        $holder->beginTransaction();

        foreach (['audit_log' => 'actor_id', 'iam_session' => 'user_id'] as $table => $column) {
            $holder->fetchFirstColumn(
                \sprintf('SELECT id FROM %s WHERE %s = ? AND organization_id = ? FOR UPDATE', $table, $column),
                [$this->person, self::SECOND],
            );
        }

        try {
            $this->remove($this->person);
        } finally {
            $holder->rollBack();
            $holder->close();
        }

        self::assertResponseStatusCodeSame(204);
        $this->assertSame([], $this->tablesNaming($this->person, self::FIRST));
    }

    private function assertFailsOverTheRoute(): void
    {
        $this->remove($this->person);
        self::assertResponseStatusCodeSame(500);
    }

    private function assertFailsAsTheOperator(): void
    {
        try {
            $this->service(ScopedTenantContext::class)->reset();
            $this->service(OrganizationScope::class)->within(
                self::FIRST,
                fn () => $this->service(RemoveFromOrganization::class)->run($this->person),
            );
            $this->fail('The act did not reach its last write.');
        } catch (RuntimeException $runtimeException) {
            $this->assertSame('after every write', $runtimeException->getMessage());
        }
    }

    private function remove(string $personId, string $password = 'functional-password'): void
    {
        $this->client->request(
            Request::METHOD_POST,
            \sprintf('/api/v1/backoffice/users/%s/remove', $personId),
            server: [
                'CONTENT_TYPE' => 'application/json',
                'HTTP_ACCEPT' => 'application/json',
                'HTTP_ORIGIN' => 'http://localhost',
            ],
            content: \json_encode(['currentPassword' => $password], JSON_THROW_ON_ERROR),
        );
    }

    private function join(string $personId, string $organizationId, Role $role): void
    {
        $this->seatMember($personId, $organizationId, [$role->value]);
        $this->service(SessionRepository::class)->save(Session::start(
            Uuid::generate(),
            $personId,
            $organizationId,
            'A browser',
            '127.0.0.1',
            $this->service(Clock::class)->now()->modify('+1 day'),
        ));
        $this->plantRowsNaming($personId, $organizationId);
    }

    private function owner(): Connection
    {
        return OwnerConnection::beside($this->connection);
    }
}
