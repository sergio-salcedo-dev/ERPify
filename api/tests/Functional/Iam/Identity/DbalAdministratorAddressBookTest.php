<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Iam\Identity;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Erpify\Iam\Identity\Domain\Entity\User;
use Erpify\Iam\Identity\Domain\HashedPassword;
use Erpify\Iam\Identity\Infrastructure\Persistence\Doctrine\DbalAdministratorAddressBook;
use Erpify\Organization\Membership\Application\OrganizationAdministrators;
use Erpify\Shared\Access\Domain\Role;
use Erpify\Shared\Clock\Domain\Clock;
use Erpify\Shared\Uuid\Domain\Uuid;
use Erpify\Tests\Double\Tenancy\FixedTenantContext;
use Erpify\Tests\Functional\SeatsAnOrganization;
use Erpify\Tests\Unit\Iam\Identity\Domain\Entity\Mother\UserMother;
use Override;
use PHPUnit\Framework\Attributes\CoversClass;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Drives the read of who else must hear about an administrator's locked second step, against real Postgres: every
 * other active account whose membership is active and holds `ADMIN`, and nobody else — **a password lockout included**.
 * An administrator whose password is locked can still read mail, and dropping them from the alert would let an attacker
 * silence every other administrator by locking their passwords first, so the read must never filter `locked_until`.
 *
 * Addresses are generated per run and asserted by containment, so other rows can neither make this pass nor fail it.
 * Each test runs inside a rolled-back transaction and leaves nothing behind.
 *
 * @internal
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 */
#[CoversClass(DbalAdministratorAddressBook::class)]
final class DbalAdministratorAddressBookTest extends KernelTestCase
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
        $this->enterOrganization();
        $this->seatOrganization(FixedTenantContext::OTHER_ORGANIZATION_ID);
    }

    public function testEveryOtherActiveAdministratorIsAlertedAndNobodyElse(): void
    {
        $this->inRolledBackTransaction(function (): void {
            $subject = $this->seed(Role::ADMIN);
            $other = $this->seed(Role::ADMIN);
            $passwordLocked = $this->seed(Role::ADMIN, function (User $user): void {
                $now = $this->now();

                for ($attempt = 0; $attempt < User::MAX_FAILED_ATTEMPTS; ++$attempt) {
                    $user->recordFailedAttempt($now);
                }

                $this->assertTrue($user->isLockedAt($now), 'the aggregate really locked before it was written');
            });
            $suspended = $this->seed(Role::ADMIN, status: 'SUSPENDED');
            $closed = $this->seed(Role::ADMIN, static function (User $user): void {
                UserMother::putOutOfService($user);
            });
            $viewer = $this->seed(Role::VIEWER);
            $elsewhere = $this->seed(Role::ADMIN, organizationId: FixedTenantContext::OTHER_ORGANIZATION_ID);

            $recipients = (new DbalAdministratorAddressBook($this->connection, $this->administrators()))
                ->activeAdministratorsOtherThan($subject[0])
            ;
            // By id, so an address paired with another administrator's id is a failure.
            $addresses = \array_column($recipients, 'email', 'userId');

            $this->assertSame($other[1], $addresses[$other[0]] ?? null);
            $this->assertContains($passwordLocked[1], $addresses, 'a password lockout never silences the alert');
            $this->assertNotContains($subject[1], $addresses, 'the locked identity is told as the owner, not here');
            $this->assertNotContains($suspended[1], $addresses);
            $this->assertNotContains($closed[1], $addresses);
            $this->assertNotContains($viewer[1], $addresses);
            $this->assertNotContains($elsewhere[1], $addresses, 'an administrator of another organization');
        });
    }

    /**
     * @param (callable(User): void)|null $shape
     *
     * @return array{string, string} the identity's id and address
     */
    private function seed(
        Role $role,
        ?callable $shape = null,
        string $organizationId = FixedTenantContext::ORGANIZATION_ID,
        string $status = 'ACTIVE',
    ): array {
        $id = Uuid::generate();
        $email = \sprintf('admin-book-%s@erpify.test', \str_replace('-', '', $id));
        $user = User::register($id, $email, HashedPassword::fromHash('hashed-' . $id));

        if (null !== $shape) {
            $shape($user);
        }

        $user->pullDomainEvents();
        $this->entityManager->persist($user);
        $this->entityManager->flush();
        $this->seatMember($id, $organizationId, [$role->value], $status);

        return [$id, $email];
    }

    private function administrators(): OrganizationAdministrators
    {
        $administrators = self::getContainer()->get(OrganizationAdministrators::class);
        $this->assertInstanceOf(OrganizationAdministrators::class, $administrators);

        return $administrators;
    }

    private function now(): DateTimeImmutable
    {
        $clock = self::getContainer()->get(Clock::class);
        $this->assertInstanceOf(Clock::class, $clock);

        return $clock->now();
    }

    /**
     * @param callable(): void $testBody
     */
    private function inRolledBackTransaction(callable $testBody): void
    {
        $this->connection->beginTransaction();

        try {
            $testBody();
        } finally {
            if ($this->connection->isTransactionActive()) {
                $this->connection->rollBack();
            }

            $this->entityManager->clear();
        }
    }
}
