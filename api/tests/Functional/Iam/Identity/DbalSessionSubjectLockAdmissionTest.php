<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Iam\Identity;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Erpify\Iam\Identity\Domain\Entity\User;
use Erpify\Iam\Identity\Domain\Enum\IdentityStatus;
use Erpify\Iam\Identity\Domain\Exception\InvalidIdentityTransition;
use Erpify\Iam\Identity\Infrastructure\Persistence\Doctrine\DbalSessionSubjectLock;
use Erpify\Iam\Session\Domain\SubjectAdmission;
use Erpify\Organization\Membership\Application\FindMembershipStanding;
use Erpify\Shared\Uuid\Domain\Uuid;
use Erpify\Tests\DataFixtures\UserFixtureFactory;
use Erpify\Tests\Double\Tenancy\FixedTenantContext;
use Erpify\Tests\Functional\SeatsAnOrganization;
use Override;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Throwable;

/**
 * The admission rule lives twice — in the adapter that answers a login's mint from the locked row, and in
 * `User::ensureActive()`, which every re-authentication and the firewall's wall weigh — because the session
 * context may not read the identity aggregate. This holds the two in agreement over every status the identity
 * can carry, read through the real adapter against Postgres. The cases are derived from
 * {@see IdentityStatus::cases()}, so a status added to the enum runs here before anything decides how it admits.
 *
 * Each case seeds its row inside a transaction that always rolls back.
 *
 * @internal
 */
#[CoversClass(DbalSessionSubjectLock::class)]
final class DbalSessionSubjectLockAdmissionTest extends KernelTestCase
{
    use SeatsAnOrganization;

    private EntityManagerInterface $entityManager;

    private Connection $connection;

    #[Override]
    protected function setUp(): void
    {
        self::bootKernel();

        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $this->assertInstanceOf(EntityManagerInterface::class, $entityManager);
        $this->entityManager = $entityManager;
        $this->connection = $entityManager->getConnection();
    }

    #[DataProvider('provideTheMintAndTheAggregateAdmitTheSameStatusesCases')]
    public function testTheMintAndTheAggregateAdmitTheSameStatuses(IdentityStatus $status): void
    {
        $userId = Uuid::generate();
        $user = UserFixtureFactory::createWithPasswordHash(
            $userId,
            \sprintf('admission-%s@erpify.test', \str_replace('-', '', $userId)),
            'hashed-password-placeholder',
            $status->value,
        );

        $this->connection->beginTransaction();

        try {
            $this->entityManager->persist($user);
            $this->entityManager->flush();
            $this->entityManager->clear();
            $this->seatMember($userId);

            $admission = $this->lock()->holdForAdmission($userId, FixedTenantContext::ORGANIZATION_ID);
        } finally {
            $this->connection->rollBack();
        }

        $this->assertSame(
            $this->whatTheAggregateSays($user),
            $admission,
            \sprintf('the mint and User::ensureActive() disagree about %s', $status->value),
        );
    }

    /**
     * @return iterable<string, array{IdentityStatus}>
     */
    public static function provideTheMintAndTheAggregateAdmitTheSameStatusesCases(): iterable
    {
        foreach (IdentityStatus::cases() as $status) {
            yield $status->value => [$status];
        }
    }

    public function testAnIdentityWithNoRowIsGone(): void
    {
        $this->connection->beginTransaction();

        try {
            $admission = $this->lock()->holdForAdmission(
                Uuid::generate(),
                FixedTenantContext::ORGANIZATION_ID,
            );
        } finally {
            $this->connection->rollBack();
        }

        $this->assertSame(SubjectAdmission::Gone, $admission);
    }

    /**
     * What the organization being entered says of an active account: its member may work, a suspended one may not, and
     * one of another organization alone is nobody there.
     */
    #[DataProvider('provideAnActiveAccountIsAdmittedAsTheOrganizationSaysCases')]
    public function testAnActiveAccountIsAdmittedAsTheOrganizationSays(
        string $organizationId,
        string $status,
        SubjectAdmission $expected,
    ): void {
        $userId = Uuid::generate();
        $this->connection->beginTransaction();

        try {
            $this->entityManager->persist(
                UserFixtureFactory::createWithPasswordHash($userId, $userId . '@erpify.test', 'unusable'),
            );
            $this->entityManager->flush();
            $this->seatMember($userId, $organizationId, [], $status);

            $admission = $this->lock()->holdForAdmission($userId, FixedTenantContext::ORGANIZATION_ID);
        } finally {
            $this->connection->rollBack();
            $this->entityManager->clear();
        }

        $this->assertSame($expected, $admission);
    }

    /**
     * @return iterable<string, array{string, string, SubjectAdmission}>
     */
    public static function provideAnActiveAccountIsAdmittedAsTheOrganizationSaysCases(): iterable
    {
        [$here, $elsewhere] = [FixedTenantContext::ORGANIZATION_ID, FixedTenantContext::OTHER_ORGANIZATION_ID];

        yield 'a member' => [$here, 'ACTIVE', SubjectAdmission::Admissible];
        yield 'a suspended member' => [$here, 'SUSPENDED', SubjectAdmission::Suspended];
        yield 'a member of another alone' => [$elsewhere, 'ACTIVE', SubjectAdmission::Gone];
    }

    /** A sign-in rests on one password, and is admitted only while it is the identity's. */
    #[DataProvider('provideASignInIsAdmittedWithThePasswordTheIdentityHasCases')]
    public function testASignInIsAdmittedWithThePasswordTheIdentityHas(
        ?string $signedInWith,
        SubjectAdmission $expected,
    ): void {
        $userId = Uuid::generate();
        $this->connection->beginTransaction();

        try {
            $this->entityManager->persist(
                UserFixtureFactory::createWithPasswordHash($userId, $userId . '@erpify.test', 'the stored one'),
            );
            $this->entityManager->flush();
            $this->seatMember($userId);

            $admission = $this->lock()->holdForSignIn($userId, FixedTenantContext::ORGANIZATION_ID, $signedInWith);
        } finally {
            $this->connection->rollBack();
            $this->entityManager->clear();
        }

        $this->assertSame($expected, $admission);
    }

    /**
     * @return iterable<string, array{string|null, SubjectAdmission}>
     */
    public static function provideASignInIsAdmittedWithThePasswordTheIdentityHasCases(): iterable
    {
        yield 'the same one' => ['the stored one', SubjectAdmission::Admissible];
        yield 'another' => ['the one before', SubjectAdmission::PasswordReplaced];
        yield 'none' => [null, SubjectAdmission::PasswordReplaced];
    }

    private function lock(): DbalSessionSubjectLock
    {
        $memberships = self::getContainer()->get(FindMembershipStanding::class);
        $this->assertInstanceOf(FindMembershipStanding::class, $memberships);

        return new DbalSessionSubjectLock($this->connection, $memberships);
    }

    private function whatTheAggregateSays(User $user): SubjectAdmission
    {
        try {
            $user->ensureActive();
        } catch (InvalidIdentityTransition) {
            return SubjectAdmission::Gone;
        } catch (Throwable $unexpected) {
            $this->fail('ensureActive() raised something no admission maps: ' . $unexpected::class);
        }

        return SubjectAdmission::Admissible;
    }
}
