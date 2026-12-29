<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Organization;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Erpify\Iam\Identity\Application\FulfilIdentityErasure;
use Erpify\Iam\Identity\Domain\Repository\UserRepository;
use Erpify\Iam\Invitation\Application\SendInvitation;
use Erpify\Iam\Invitation\Domain\Exception\FirstAdministratorHasAccount;
use Erpify\Iam\Invitation\Infrastructure\InvitedFirstAdministrator;
use Erpify\Organization\Organization\Application\FirstAdministrator;
use Erpify\Organization\Organization\Application\ProvisionOrganization;
use Erpify\Organization\Organization\Domain\Exception\InstallationNotIsolated;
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
use Throwable;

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
#[CoversClass(FirstAdministratorHasAccount::class)]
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
     * What the files that ship owe is written here in full, so whoever settles a line finds this test red, and the
     * day there is none it becomes the test of a second organization.
     */
    #[Test]
    public function aSecondOrganizationWaitsForWhatTheCommittedRegistriesOwe(): void
    {
        $this->seatOrganization();
        $committed = TenancyRegistryCopy::committed();

        try {
            $owed = $committed->debts($this->connection)->outstanding();
        } finally {
            $committed->discard();
        }

        $this->assertSame([
            '.tenant-isolation-policy: backoffice_invitation_create is not isolated yet.',
            '.tenant-entry-points: identity:gdpr:erase-subject is not isolated yet.',
        ], $owed);

        try {
            $this->service(ProvisionOrganization::class)->provision('Other Corp', self::ADDRESS);
            $this->fail('a second organization was created while something is owed');
        } catch (InstallationNotIsolated $refusal) {
            $this->assertSame($owed, $refusal->debts);
        }

        $this->assertNothingWasAdded();
    }

    #[Test]
    public function theOrganizationItsAdministratorAndItsTrailAreWrittenTogether(): void
    {
        $this->seatOrganization();

        $organization = $this->provisioning()->provision('Other Corp', self::ADDRESS);

        $this->assertTrue($organization->mailerAccepted, 'the sender could not read the invitation back');
        self::assertEmailCount(1);

        $userId = $this->owner->fetchOne(
            "SELECT id FROM identity_user WHERE email = ? AND status = 'INVITED'",
            [self::ADDRESS],
        );
        $this->assertIsString($userId);
        $this->assertSame(
            [[$userId, $organization->id, '["ADMIN"]', 'ACTIVE']],
            \array_map(\array_values(...), $this->owner->fetchAllAssociative(
                'SELECT user_id, organization_id, roles::text, status FROM membership',
            )),
        );
        $this->assertSame(
            [['id' => $organization->invitationId, 'organization_id' => $organization->id, 'status' => 'SENT']],
            $this->owner->fetchAllAssociative('SELECT id, organization_id, status FROM iam_invitation'),
        );
        $this->assertSame(
            [
                ['ORGANIZATION_PROVISIONED', 'system', $organization->id, $organization->id],
                ['USER_ROLES_GRANTED', 'system', $userId, $organization->id],
            ],
            \array_map(\array_values(...), $this->owner->fetchAllAssociative(
                'SELECT action, actor_type, resource_id, organization_id FROM audit_log ORDER BY action',
            )),
        );
    }

    /**
     * @param class-string<Throwable> $refusal
     */
    #[Test]
    #[DataProvider('provideAnOrganizationWhoseAdministratorCannotBeInvitedIsNotCreatedCases')]
    public function anOrganizationWhoseAdministratorCannotBeInvitedIsNotCreated(string $address, string $refusal): void
    {
        $this->seatOrganization();
        $person = UserFixtureFactory::create(Uuid::generate(), 'known@erpify.test', 'a-password');
        $person->pullDomainEvents();
        $this->service(UserRepository::class)->save($person);

        try {
            $this->provisioning()->provision('Other Corp', $address);
            $this->fail('the organization was created');
        } catch (Throwable $throwable) {
            $this->assertInstanceOf($refusal, $throwable, $throwable->getMessage());
        }

        $this->assertNothingWasAdded(people: 1);
    }

    /**
     * @return iterable<string, array{string, class-string<Throwable>}>
     */
    public static function provideAnOrganizationWhoseAdministratorCannotBeInvitedIsNotCreatedCases(): iterable
    {
        yield 'a person who has an account' => ['Known@Erpify.test', FirstAdministratorHasAccount::class];
        yield 'an address that is not one' => ['not-an-address', ValidationFailedException::class];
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
        $this->assertSame([self::ADDRESS], $this->owner->fetchFirstColumn('SELECT email FROM identity_user'));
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

    #[Test]
    public function ofTwoAtOnceWithOneAdministratorTheSecondIsRefused(): void
    {
        $this->seatOrganization();

        $this->assertSame('first-administrator-has-account', $this->whatTheRivalGets(
            fn (): mixed => $this->provisioning()->provision('Other Corp', self::ADDRESS),
            fn (): Process => $this->rivalProvision('Third Corp', self::ADDRESS),
        ));
        $this->assertFalse($this->owner->fetchOne("SELECT 1 FROM organization WHERE name = 'Third Corp'"));
        $this->assertSame([self::ADDRESS], $this->owner->fetchFirstColumn('SELECT email FROM identity_user'));
    }

    /**
     * An organization that exists invites the same person meanwhile: they are the new one's administrator, and the
     * other's invitation is for somebody already known.
     */
    #[Test]
    public function anInvitationOfTheSamePersonWaitsAndFindsThemKnown(): void
    {
        $this->seatOrganization();

        $this->assertSame('done', $this->whatTheRivalGets(
            fn (): mixed => $this->provisioning()->provision('Other Corp', self::ADDRESS),
            fn (): Process => $this->rival('invite', FixedTenantContext::ORGANIZATION_ID, self::ADDRESS),
        ));
        $this->assertSame(
            ['["' . Role::ADMIN->value . '"]'],
            $this->owner->fetchFirstColumn('SELECT roles FROM membership'),
        );
        $this->assertSame(2, $this->owner->fetchOne('SELECT COUNT(*) FROM iam_invitation'));
    }

    /** The same two the other way round: the person is known by the time the organization would have them. */
    #[Test]
    public function aProvisionThatWaitedForAnInvitationOfTheSamePersonIsRefused(): void
    {
        $this->seatOrganization();
        $this->enterOrganization();

        $this->assertSame('first-administrator-has-account', $this->whatTheRivalGets(
            fn (): mixed => $this->service(SendInvitation::class)->invite(self::ADDRESS, Role::EDITOR),
            fn (): Process => $this->rivalProvision('Other Corp', self::ADDRESS),
        ));
        $this->assertFalse($this->owner->fetchOne("SELECT 1 FROM organization WHERE name = 'Other Corp'"));
        $this->assertSame(1, $this->owner->fetchOne('SELECT COUNT(*) FROM iam_invitation'));
        $this->assertSame(['["EDITOR"]'], $this->owner->fetchFirstColumn('SELECT roles FROM membership'));
    }

    /** Once the erasure commits the address is nobody's, and the administrator is somebody new. */
    #[Test]
    public function aProvisionThatWaitedForTheErasureOfThePersonInvitesSomebodyNew(): void
    {
        $this->seatOrganization();
        $this->enterOrganization();
        $person = Uuid::generate();
        $user = UserFixtureFactory::create($person, self::ADDRESS, 'a-password');
        $user->pullDomainEvents();
        $this->service(UserRepository::class)->save($user);
        $this->seatMember($person);

        $this->assertSame('done', $this->whatTheRivalGets(
            fn (): mixed => $this->service(FulfilIdentityErasure::class)->execute($person),
            fn (): Process => $this->rivalProvision('Other Corp', self::ADDRESS),
        ));

        $people = $this->owner->fetchFirstColumn('SELECT id FROM identity_user');
        $this->assertCount(1, $people);
        $this->assertNotContains($person, $people);
        $this->assertSame($people, $this->owner->fetchFirstColumn('SELECT invited_user_id FROM iam_invitation'));
        $this->assertSame($people, $this->owner->fetchFirstColumn(
            'SELECT user_id FROM membership m JOIN organization o ON o.id = m.organization_id '
            . "WHERE o.name = 'Other Corp'",
        ));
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

    private function assertNothingWasAdded(int $people = 0): void
    {
        $this->service(EntityManagerInterface::class)->clear();
        self::assertEmailCount(0);
        $this->assertSame(
            [1, $people, 0, 0, 0, 0],
            \array_map(
                fn (string $table): mixed => $this->owner->fetchOne('SELECT COUNT(*) FROM ' . $table),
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
