<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Iam\Invitation;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Erpify\Iam\Identity\Application\AccountActPolicy;
use Erpify\Iam\Identity\Application\ChangeUserStatus;
use Erpify\Iam\Identity\Application\FulfilIdentityErasure;
use Erpify\Iam\Identity\Application\SecondStep;
use Erpify\Iam\Identity\Domain\Entity\User;
use Erpify\Iam\Identity\Domain\Repository\UserRepository;
use Erpify\Iam\Identity\Infrastructure\Security\SecurityUser;
use Erpify\Iam\Invitation\Application\AcceptanceProof;
use Erpify\Iam\Invitation\Application\AcceptInvitation;
use Erpify\Iam\Invitation\Application\SendInvitation;
use Erpify\Shared\Access\Domain\Role;
use Erpify\Shared\Persistence\Application\TransactionManager;
use Erpify\Shared\Uuid\Domain\Uuid;
use Erpify\Tests\DataFixtures\UserFixtureFactory;
use Erpify\Tests\Double\Tenancy\FixedTenantContext;
use Erpify\Tests\Functional\Iam\RunsARivalProcess;
use Erpify\Tests\Functional\ResolvesContainerServices;
use Erpify\Tests\Functional\SeatsAnOrganization;
use Erpify\Tests\Support\Database\OwnerConnection;
use Override;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Process\Process;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;

/**
 * One organization acts on the whole account of its member while the person accepts the invitation of another. An
 * account is acted on whole only by its one organization, so whichever commits first decides, and the other is told.
 *
 * The one that comes second runs in a process of its own and is seen waiting for the first.
 *
 * @internal
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects") two use cases of two contexts, in two processes
 */
#[CoversClass(AccountActPolicy::class)]
#[CoversClass(AcceptInvitation::class)]
final class AccountActAgainstAnAcceptanceElsewhereFunctionalTest extends KernelTestCase
{
    use ResolvesContainerServices;
    use RunsARivalProcess;
    use SeatsAnOrganization;

    private const string ACTS = FixedTenantContext::ORGANIZATION_ID;

    private const string INVITES = FixedTenantContext::OTHER_ORGANIZATION_ID;

    private const string ADDRESS = 'of-one-organization@erpify.test';

    private Connection $connection;

    private Connection $owner;

    private string $person;

    private string $administrator;

    private string $token;

    #[Override]
    protected function setUp(): void
    {
        self::bootKernel();
        $this->connection = $this->service(Connection::class);
        $this->owner = OwnerConnection::beside($this->connection);
        $this->empty();

        $this->person = $this->account(self::ADDRESS);
        $this->administrator = $this->account('administrator@erpify.test');
        $this->seatMember($this->person, self::ACTS, [Role::VIEWER->value]);
        $this->seatMember($this->administrator, self::ACTS, [Role::ADMIN->value]);

        $this->enterOrganization(self::INVITES);
        $this->token = $this->service(SendInvitation::class)->invite(self::ADDRESS, Role::VIEWER)->acceptToken;
        $this->service(EntityManagerInterface::class)->clear();
    }

    protected function tearDown(): void
    {
        $this->empty();
        parent::tearDown();
    }

    #[Test]
    #[DataProvider('provideAnActThatWaitedForTheAcceptanceIsRefusedCases')]
    public function anActThatWaitedForTheAcceptanceIsRefused(string $act): void
    {
        // An unlock with nothing to unlock answers without asking whose the account is.
        $this->owner->executeStatement(
            "UPDATE identity_user SET failed_attempts = 10, locked_until = '2100-01-01' WHERE id = ?",
            [$this->person],
        );
        $before = $this->owner->fetchAllNumeric('SELECT * FROM identity_user WHERE id = ?', [$this->person]);

        $rival = $this->service(TransactionManager::class)->transactional(function () use ($act): Process {
            $this->service(AcceptInvitation::class)->accept($this->token, AcceptanceProof::ofAccount(
                static fn (string $accountId): SecondStep => SecondStep::notRequired($accountId),
            ));
            $rival = $this->rival($act, self::ACTS, $this->person, $this->administrator);
            $this->untilItWaitsFor($this->connection, $rival);

            return $rival;
        });

        $this->assertSame('account-not-manageable', $this->outcomeOf($rival));
        $this->assertSame(
            $before,
            $this->owner->fetchAllNumeric('SELECT * FROM identity_user WHERE id = ?', [$this->person]),
        );
        $this->assertSame([self::ACTS, self::INVITES], $this->organizationsOfThePerson());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideAnActThatWaitedForTheAcceptanceIsRefusedCases(): iterable
    {
        yield 'deactivate' => ['deactivate'];
        yield 'unlock' => ['unlock'];
        yield 'reset the second factor' => ['reset-second-factor'];
        yield 'erase' => ['erase'];
    }

    #[Test]
    #[DataProvider('provideAnAcceptanceThatWaitedForTheActLetsNobodyInCases')]
    public function anAcceptanceThatWaitedForTheActLetsNobodyIn(string $act, string $answer): void
    {
        $this->enterOrganization(self::ACTS);
        $this->actAsTheAdministrator();

        $rival = $this->service(TransactionManager::class)->transactional(function () use ($act): Process {
            match ($act) {
                'deactivate' => $this->service(ChangeUserStatus::class)->deactivate($this->person),
                default => $this->service(FulfilIdentityErasure::class)->execute($this->person),
            };
            $rival = $this->rival('accept-with-the-account', self::INVITES, $this->token);
            $this->untilItWaitsFor($this->connection, $rival);

            return $rival;
        });

        $this->assertSame($answer, $this->outcomeOf($rival));
        $this->assertNotContains(self::INVITES, $this->organizationsOfThePerson());
        $this->assertSame(['SENT'], $this->owner->fetchFirstColumn('SELECT status FROM iam_invitation'));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function provideAnAcceptanceThatWaitedForTheActLetsNobodyInCases(): iterable
    {
        yield 'deactivate' => ['deactivate', 'invalid-token'];
        yield 'erase' => ['erase', 'invalid-current-password'];
    }

    /** The console may act on anybody's account, so whoever is to be refused has to be signed in. */
    private function actAsTheAdministrator(): void
    {
        $administrator = $this->service(UserRepository::class)->findById($this->administrator);
        $this->assertInstanceOf(User::class, $administrator);
        $this->service(RequestStack::class)->push(new Request());
        $this->service(TokenStorageInterface::class)
            ->setToken(new UsernamePasswordToken(new SecurityUser($administrator), 'main'))
        ;
    }

    private function account(string $address): string
    {
        $id = Uuid::generate();
        $user = UserFixtureFactory::create($id, $address, 'a-password');
        $user->pullDomainEvents();
        $this->service(UserRepository::class)->save($user);

        return $id;
    }

    /**
     * @return list<mixed>
     */
    private function organizationsOfThePerson(): array
    {
        return $this->owner->fetchFirstColumn(
            'SELECT organization_id FROM membership WHERE user_id = ? ORDER BY organization_id',
            [$this->person],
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
