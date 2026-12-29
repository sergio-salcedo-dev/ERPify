<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Iam\Identity;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Erpify\Iam\Identity\Application\CorruptIdentityRow;
use Erpify\Iam\Identity\Domain\Entity\User;
use Erpify\Iam\Identity\Domain\HashedPassword;
use Erpify\Iam\Identity\Infrastructure\Persistence\Doctrine\DbalUntoldLockoutDirectory;
use Erpify\Shared\Uuid\Domain\Uuid;
use Override;
use PHPUnit\Framework\Attributes\CoversClass;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Drives the candidate query against REAL Postgres, which is the only layer where the comparison of the two ordinals
 * can go red: a unit test's directory double deliberately reimplements none of it.
 *
 * Ids are generated per run and asserted by containment, so the shared dev database's own rows — which may
 * well include locked identities of their own — can neither make this pass nor fail it. Each test runs inside
 * a rolled-back transaction and leaves nothing behind.
 *
 * @internal
 */
#[CoversClass(DbalUntoldLockoutDirectory::class)]
final class DbalUntoldLockoutDirectoryTest extends KernelTestCase
{
    private const string PROBE = '2026-08-11T12:00:00+00:00';

    private EntityManagerInterface $entityManager;

    private Connection $connection;

    private DbalUntoldLockoutDirectory $directory;

    #[Override]
    protected function setUp(): void
    {
        self::bootKernel();

        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $this->assertInstanceOf(EntityManagerInterface::class, $entityManager);
        $this->entityManager = $entityManager;
        $this->connection = $entityManager->getConnection();

        $this->directory = new DbalUntoldLockoutDirectory($this->connection);
    }

    /**
     * The lock itself does not matter: one that lapsed, or was lifted, untold is a candidate like one in force.
     */
    public function testItReturnsTheIdentitiesWhoseLatestLockoutIsUntold(): void
    {
        $this->inRolledBackTransaction(function (): void {
            $locked = $this->seed($this->lock(...));
            $lifted = $this->seed(function (User $user): void {
                $this->lock($user);
                $user->clearLockout();
            });
            $told = $this->seed(function (User $user): void {
                $this->lock($user);
                $user->markLockoutNotified(1, $this->probe());
            });
            $lockedAgainSinceTold = $this->seed(function (User $user): void {
                $this->lock($user);
                $user->clearLockout();
                $this->lock($user);
                $user->markLockoutNotified(1, $this->probe());
            });
            $neverLocked = $this->seed(static function (User $user): void {
            });

            $found = $this->directory->lockouts();

            $this->assertContains($locked, $found);
            $this->assertContains($lifted, $found, 'a lift is not a notice');
            $this->assertContains($lockedAgainSinceTold, $found, 'the notice of one lockout told another');
            $this->assertNotContains($told, $found);
            $this->assertNotContains($neverLocked, $found);
        });
    }

    /**
     * A row that is not an identity id stops the sweep instead of shrinking it. Driven through a mocked
     * connection because the schema cannot produce one — `identity_user.id` is a non-null `uuid` — which is
     * exactly why the guard needs a test of its own: nothing else in the tree goes red if it is deleted, and
     * what it would silently become is a locked owner omitted from the sweep with no record of the omission.
     */
    public function testACorruptRowStopsTheSweepRatherThanShrinkingIt(): void
    {
        // A stub, not a mock: the call is the test's input, not an expectation about it — the assertion is
        // the throw. Configuring it as a mock with no expectation is what PHPUnit notices.
        $connection = $this->createStub(Connection::class);
        $connection->method('fetchFirstColumn')->willReturn([42]);

        $this->expectException(CorruptIdentityRow::class);

        (new DbalUntoldLockoutDirectory($connection))->lockouts();
    }

    /**
     * Drives the aggregate rather than writing the columns by hand, so the ORM mapping is exercised on the way in.
     *
     * @param callable(User): void $shape
     */
    private function seed(callable $shape): string
    {
        $id = Uuid::generate();
        $user = User::register(
            $id,
            \sprintf('locked-%s@erpify.test', $id),
            HashedPassword::fromHash('hashed-' . $id),
        );
        $shape($user);
        $user->pullDomainEvents();

        $this->entityManager->persist($user);
        $this->entityManager->flush();

        return $id;
    }

    private function lock(User $user): void
    {
        for ($attempt = 0; $attempt < User::MAX_FAILED_ATTEMPTS; ++$attempt) {
            $user->recordFailedAttempt($this->probe());
        }

        $this->assertTrue($user->isLockedAt($this->probe()));
    }

    private function probe(): DateTimeImmutable
    {
        return new DateTimeImmutable(self::PROBE);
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
        }
    }
}
