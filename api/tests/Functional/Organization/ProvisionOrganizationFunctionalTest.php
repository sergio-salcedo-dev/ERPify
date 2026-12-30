<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Organization;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Erpify\Iam\Identity\Application\FulfilIdentityErasure;
use Erpify\Iam\Identity\Domain\Repository\UserRepository;
use Erpify\Iam\Invitation\Application\SendInvitation;
use Erpify\Iam\Invitation\Infrastructure\InvitedFirstAdministrator;
use Erpify\Organization\Organization\Application\FirstAdministrator;
use Erpify\Organization\Organization\Application\ProvisionOrganization;
use Erpify\Organization\Organization\Infrastructure\Persistence\Doctrine\DoctrineOrganizationRepository;
use Erpify\Shared\Access\Domain\Role;
use Erpify\Shared\Persistence\Application\TransactionManager;
use Erpify\Shared\Uuid\Domain\Uuid;
use Erpify\Tests\DataFixtures\UserFixtureFactory;
use Erpify\Tests\Double\Tenancy\FixedTenantContext;
use Erpify\Tests\Functional\Iam\RunsARivalProcess;
use Erpify\Tests\Functional\ResolvesContainerServices;
use Erpify\Tests\Functional\SeatsAnOrganization;
use Erpify\Tests\Support\Database\OwnerConnection;
use Erpify\Tests\Support\TenancyRegistryCopy;
use Erpify\Tests\Unit\Shared\Audit\Infrastructure\Double\RecordingAuditLogger;
use Override;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Process\Process;
use Symfony\Component\Validator\Exception\ValidationFailedException;

/**
 * A provision against the real database, as the role the application runs with: what it leaves when it succeeds, that
 * it leaves nothing when it does not, and what two at once leave.
 *
 * @internal
 *
 * @SuppressWarnings("PHPMD.TooManyPublicMethods") one test for each thing that stops it
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects") the use case writes in three contexts and each is read back
 */
#[CoversClass(ProvisionOrganization::class)]
#[CoversClass(InvitedFirstAdministrator::class)]
#[CoversClass(SendInvitation::class)]
#[CoversClass(DoctrineOrganizationRepository::class)]
final class ProvisionOrganizationFunctionalTest extends KernelTestCase
{
    use ResolvesContainerServices;
    use RunsARivalProcess;
    use SeatsAnOrganization;

    private const string ADDRESS = 'first-admin@erpify.test';

    private Connection $connection;

    private Connection $owner;

    #[Override]
    protected function setUp(): void
    {
        self::bootKernel();
        $this->connection = $this->service(Connection::class);
        $this->owner = OwnerConnection::beside($this->connection);
        $this->empty();
    }

    protected function tearDown(): void
    {
        $this->empty();
        parent::tearDown();
    }

    /**
     * The files that ship are read, and not copies that were settled for the test. Whoever adds a table, a route or a
     * command that is not isolated yet finds this red, because no installation could take another organization then.
     */
    #[Test]
    public function theCommittedRegistriesOweNothingSoASecondOrganizationIsCreated(): void
    {
        $this->seatOrganization();
        $committed = TenancyRegistryCopy::committed();

        try {
            $this->assertSame([], $committed->debts($this->connection)->outstanding());
        } finally {
            $committed->discard();
        }

        $this->service(ProvisionOrganization::class)->provision('Other Corp', self::ADDRESS);

        $this->assertSame(2, $this->owner->fetchOne('SELECT COUNT(*) FROM organization'));
    }

    #[Test]
    public function theOrganizationItsInvitationAndItsTrailAreWrittenTogetherAndNobodyExistsYet(): void
    {
        $this->seatOrganization();

        $organization = $this->provisioning()->provision('Other Corp', self::ADDRESS);

        $this->assertTrue($organization->mailerAccepted, 'the sender could not read the invitation back');
        self::assertEmailCount(1);
        $this->assertSame([0, 0], [$this->rowsOf('identity_user'), $this->rowsOf('membership')]);
        $this->assertSame(
            [[$organization->invitationId, $organization->id, 'SENT', self::ADDRESS, '["ADMIN"]']],
            $this->owner->fetchAllNumeric('SELECT id, organization_id, status, address, roles FROM iam_invitation'),
        );
        $this->assertSame(
            [
                ['INVITATION_CREATED', 'system', $organization->invitationId, $organization->id],
                ['ORGANIZATION_PROVISIONED', 'system', $organization->id, $organization->id],
                ['USER_ROLES_REQUESTED', 'system', $organization->invitationId, $organization->id],
            ],
            $this->owner->fetchAllNumeric(
                'SELECT action, actor_type, resource_id, organization_id FROM audit_log ORDER BY action',
            ),
        );
    }

    /** Whoever has an account is invited as anybody is, and neither the rows nor the answer say which it was. */
    #[Test]
    public function anAddressThatHasAnAccountIsInvitedTheSameWay(): void
    {
        $this->seatOrganization();
        $this->plantAPerson('known@erpify.test');
        $before = $this->owner->fetchAllAssociative('SELECT * FROM identity_user');

        $known = $this->provisioning()->provision('Other Corp', 'Known@Erpify.test');
        $fresh = $this->provisioning()->provision('Third Corp', self::ADDRESS);

        self::assertEmailCount(2);
        $this->assertSame($before, $this->owner->fetchAllAssociative('SELECT * FROM identity_user'));
        $this->assertSame([true, true], [$known->mailerAccepted, $fresh->mailerAccepted]);
        $this->assertSame(0, $this->rowsOf('membership'));
        $written = [];

        foreach ([$known, $fresh] as $organization) {
            $this->assertIsString($organization->invitationId);
            $this->assertFalse($this->owner->fetchOne(
                'SELECT 1 FROM iam_invitation JOIN identity_user u ON u.id = invited_user_id WHERE organization_id = ?',
                [$organization->id],
            ), 'the row points at the account');
            $written[] = [
                $this->owner->fetchAllNumeric(
                    'SELECT status, roles FROM iam_invitation WHERE organization_id = ?',
                    [$organization->id],
                ),
                $this->owner->fetchAllNumeric(
                    'SELECT action, actor_type, resource_type, metadata FROM audit_log WHERE organization_id = ? '
                    . 'ORDER BY action',
                    [$organization->id],
                ),
            ];
        }

        $this->assertSame($written[0], $written[1]);
        $this->assertCount(3, $written[0][1]);
    }

    #[Test]
    public function anOrganizationWhoseAdministratorHasNoAddressIsNotCreated(): void
    {
        $this->seatOrganization();

        try {
            $this->provisioning()->provision('Other Corp', 'not-an-address');
            $this->fail('the organization was created');
        } catch (ValidationFailedException) {
            $this->assertNothingWasAdded();
        }
    }

    #[Test]
    public function anOrganizationItsTrailCannotRecordIsNotCreated(): void
    {
        $this->seatOrganization();
        $trail = new RecordingAuditLogger();
        $trail->failOnLog = true;

        try {
            SettledProvisioning::over(self::getContainer(), $trail)->provision('Other Corp', self::ADDRESS);
            $this->fail('the organization was created');
        } catch (RuntimeException) {
            $this->assertNothingWasAdded();
        }
    }

    /**
     * The last write is the invitation's, so what fails after it finds everything already written.
     */
    #[Test]
    public function anOrganizationThatFailsOnceItsAdministratorIsInvitedIsNotCreated(): void
    {
        $this->seatOrganization();
        $administrators = new AdministratorInvitedAndThenLost(
            $this->service(FirstAdministrator::class),
            fn (): mixed => $this->connection->fetchOne('SELECT COUNT(*) FROM iam_invitation'),
        );

        try {
            SettledProvisioning::over(self::getContainer(), firstAdministrator: $administrators)
                ->provision('Other Corp', self::ADDRESS)
            ;
            $this->fail('the organization was created');
        } catch (RuntimeException) {
            $this->assertSame(1, $administrators->written, 'the premise: the invitation was written');
            $this->assertNothingWasAdded();
        }
    }

    /**
     * A name nobody can see tells no organization apart, and the first has none to be compared with.
     */
    #[Test]
    #[DataProvider('provideANameWithNothingVisibleIsRefusedCases')]
    public function aNameWithNothingVisibleIsRefused(string $name): void
    {
        try {
            $this->provisioning()->provision($name);
            $this->fail('an organization nobody can name was created');
        } catch (ValidationFailedException) {
            $this->assertSame([], $this->owner->fetchFirstColumn('SELECT name FROM organization'));
        }
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideANameWithNothingVisibleIsRefusedCases(): iterable
    {
        yield 'a zero-width space' => ["\u{200B}"];
        yield 'a byte order mark' => ["\u{FEFF}"];
        yield 'a left-to-right mark' => ["\u{200E}"];
        yield 'a word joiner' => ["\u{2060}"];
        yield 'a Hangul filler' => ["\u{3164}"];
        yield 'a soft hyphen' => ["\u{00AD}"];
        yield 'a no-break space' => ["\u{00A0}"];
        yield 'blank braille' => ["\u{2800}"];
        yield 'several of them' => [" \u{200B} \u{3164}\u{2060}"];
    }

    #[Test]
    public function ofTwoAtOnceWithOneNameTheSecondIsRefused(): void
    {
        $this->seatOrganization();

        $this->assertSame('organization-name-taken', $this->whatTheRivalGets(
            fn (): mixed => $this->provisioning()->provision('Other Corp', self::ADDRESS),
            fn (): Process => $this->rivalProvision('OTHER corp', 'another-admin@erpify.test'),
        ));
        $this->assertSame(1, $this->owner->fetchOne("SELECT COUNT(*) FROM organization WHERE name = 'Other Corp'"));
        $this->assertSame([self::ADDRESS], $this->invited());
    }

    /**
     * Each sees an installation with nobody in it until the other commits, and only one of them may be the first.
     */
    #[Test]
    public function ofTwoFirstOnesAtOnceTheSecondIsNoLongerTheFirst(): void
    {
        $this->owner->executeStatement('DELETE FROM organization');

        $this->assertSame('first-administrator-required', $this->whatTheRivalGets(
            fn (): mixed => $this->provisioning()->provision('First Corp'),
            fn (): Process => $this->rivalProvision('Other Corp', null),
        ));
        $this->assertSame(['First Corp'], $this->owner->fetchFirstColumn('SELECT name FROM organization'));
    }

    /** Two companies may choose one person, who then has two invitations to answer. */
    #[Test]
    public function ofTwoAtOnceWithOneAdministratorBothInviteThem(): void
    {
        $this->seatOrganization();

        $this->assertSame('done', $this->whatTheRivalGets(
            fn (): mixed => $this->provisioning()->provision('Other Corp', self::ADDRESS),
            fn (): Process => $this->rivalProvision('Third Corp', self::ADDRESS),
        ));
        $this->assertSame([self::ADDRESS, self::ADDRESS], $this->invited());
        $this->assertSame(0, $this->rowsOf('identity_user'));
    }

    /** It waits for the address and not for the organization, which it cannot see. */
    #[Test]
    public function anInvitationOfTheSamePersonElsewhereWaitsAndIsWritten(): void
    {
        $this->seatOrganization();

        $this->assertSame('done', $this->whatTheRivalGets(
            fn (): mixed => $this->provisioning()->provision('Other Corp', self::ADDRESS),
            fn (): Process => $this->rival('invite-administrator', FixedTenantContext::ORGANIZATION_ID, self::ADDRESS),
        ));
        $this->assertSame([self::ADDRESS, self::ADDRESS], $this->invited());
    }

    /** The same two the other way round: the one that holds the address never asks for what the provision holds. */
    #[Test]
    public function aProvisionWaitsForAnInvitationOfTheSamePersonElsewhereAndIsWritten(): void
    {
        $this->seatOrganization();
        $this->enterOrganization();

        $this->assertSame('done', $this->whatTheRivalGets(
            fn (): mixed => $this->service(SendInvitation::class)->invite(self::ADDRESS, Role::ADMIN),
            fn (): Process => $this->rivalProvision('Other Corp', self::ADDRESS),
        ));
        $this->assertSame([self::ADDRESS, self::ADDRESS], $this->invited());
    }

    /** What the operator's erasure ends is what was pending when it held the address, and this comes after. */
    #[Test]
    public function aProvisionThatWaitedForTheErasureOfThePersonLeavesItsInvitation(): void
    {
        $this->seatOrganization();
        $person = $this->plantAPerson(self::ADDRESS);
        $this->seatMember($person);

        $this->assertSame('done', $this->whatTheRivalGets(
            fn (): mixed => $this->service(FulfilIdentityErasure::class)->execute($person),
            fn (): Process => $this->rivalProvision('Other Corp', self::ADDRESS),
        ));

        $this->assertSame([0, 0], [$this->rowsOf('identity_user'), $this->rowsOf('membership')]);
        $this->assertSame([self::ADDRESS], $this->invited());
        $this->assertFalse($this->owner->fetchOne('SELECT 1 FROM iam_invitation WHERE invited_user_id = ?', [$person]));
    }

    /** The other way round: the erasure waits for the address, and then the invitation is one of those it ends. */
    #[Test]
    #[DataProvider('provideAnErasureThatWaitedForAProvisionEndsItsInvitationCases')]
    public function anErasureThatWaitedForAProvisionEndsItsInvitation(bool $hasAnAccount): void
    {
        $this->seatOrganization();

        if ($hasAnAccount) {
            $this->seatMember($this->plantAPerson(self::ADDRESS));
        }

        $this->assertSame('done', $this->whatTheRivalGets(
            fn (): mixed => $this->provisioning()->provision('Other Corp', self::ADDRESS),
            fn (): Process => $this->rival('erase-by-address', null, self::ADDRESS),
        ));

        $this->assertSame([], $this->invited());
        $this->assertSame([0, 0], [$this->rowsOf('identity_user'), $this->rowsOf('membership')]);
        $this->assertSame(2, $this->rowsOf('organization'), 'it is there, and waits for another address');
        $this->assertFalse($this->owner->fetchOne(
            'SELECT 1 FROM iam_invitation WHERE address = :address UNION ALL '
            . 'SELECT 1 FROM audit_log WHERE metadata::text LIKE :written',
            ['address' => self::ADDRESS, 'written' => '%' . self::ADDRESS . '%'],
        ));
    }

    /**
     * @return iterable<string, array{bool}>
     */
    public static function provideAnErasureThatWaitedForAProvisionEndsItsInvitationCases(): iterable
    {
        yield 'of somebody with an account' => [true];
        yield 'of somebody with none' => [false];
    }

    /**
     * @param callable(): mixed   $act
     * @param callable(): Process $rival started while the act is written and not committed
     */
    private function whatTheRivalGets(callable $act, callable $rival): string
    {
        return $this->outcomeOf($this->service(TransactionManager::class)->transactional(
            function () use ($act, $rival): Process {
                $act();
                $process = $rival();
                $this->untilItWaitsFor($this->connection, $process);

                return $process;
            },
        ));
    }

    private function rivalProvision(string $name, ?string $address): Process
    {
        return $this->rivalRunning(
            [__DIR__ . '/Fixtures/provision-organization.php'],
            ['name' => $name, 'address' => $address],
        );
    }

    private function provisioning(): ProvisionOrganization
    {
        return SettledProvisioning::over(self::getContainer());
    }

    private function plantAPerson(string $address): string
    {
        $id = Uuid::generate();
        $person = UserFixtureFactory::create($id, $address, 'a-password');
        $person->pullDomainEvents();
        $this->service(UserRepository::class)->save($person);

        return $id;
    }

    /** @return list<mixed> the addresses that have an invitation pending */
    private function invited(): array
    {
        return $this->owner->fetchFirstColumn("SELECT address FROM iam_invitation WHERE status = 'SENT'");
    }

    private function rowsOf(string $table): mixed
    {
        return $this->owner->fetchOne('SELECT COUNT(*) FROM ' . $table);
    }

    private function assertNothingWasAdded(): void
    {
        $this->service(EntityManagerInterface::class)->clear();
        self::assertEmailCount(0);
        $this->assertSame(
            [1, 0, 0, 0, 0, 0],
            \array_map(
                $this->rowsOf(...),
                ['organization', 'identity_user', 'membership', 'iam_invitation', 'audit_log', 'event_store'],
            ),
        );
    }

    private function empty(): void
    {
        $this->owner->executeStatement(
            'TRUNCATE iam_invitation, iam_session, membership, organization, identity_user, event_store, audit_log, '
            . 'identity_erasure_resweep CASCADE',
        );
    }
}
