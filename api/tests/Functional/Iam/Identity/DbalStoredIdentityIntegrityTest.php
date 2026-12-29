<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Iam\Identity;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Erpify\Iam\Identity\Application\StoredIdentityIntegrity;
use Erpify\Iam\Identity\Infrastructure\Persistence\Doctrine\DbalStoredIdentityIntegrity;
use Erpify\Shared\Uuid\Domain\Uuid;
use Override;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Proves the integrity probes against REAL Postgres, which is the only place they can be proven: every shape
 * they exist to detect is one the aggregate refuses to build, so a test over hydrated objects would be
 * asserting behaviour on states that cannot reach the reads.
 *
 * Counts are asserted as DELTAS around the seeded rows, never as absolutes: these reads span the whole table
 * and the database is shared, so an absolute would pass or fail on whatever else happens to be stored. Everything runs
 * inside a rolled-back transaction.
 *
 * @internal
 */
#[CoversClass(DbalStoredIdentityIntegrity::class)]
final class DbalStoredIdentityIntegrityTest extends KernelTestCase
{
    private EntityManagerInterface $entityManager;

    private Connection $connection;

    private StoredIdentityIntegrity $storedIdentities;

    #[Override]
    protected function setUp(): void
    {
        self::bootKernel();

        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $this->assertInstanceOf(EntityManagerInterface::class, $entityManager);
        $this->entityManager = $entityManager;
        $this->connection = $entityManager->getConnection();
        $this->storedIdentities = new DbalStoredIdentityIntegrity($this->connection);
    }

    #[Test]
    public function itCountsACredentialTheValueObjectRefuses(): void
    {
        $this->inRolledBackTransaction(function (): void {
            $before = $this->storedIdentities->identitiesWithAnUnreadableCredential();
            $this->seedIdentity(passwordHash: '');

            $this->assertSame($before + 1, $this->storedIdentities->identitiesWithAnUnreadableCredential());
        });
    }

    #[Test]
    public function itCountsAnAdmittedIdentityHoldingNoCredentialButNotAnInvitedOne(): void
    {
        $this->inRolledBackTransaction(function (): void {
            $before = $this->storedIdentities->admittedIdentitiesWithoutACredential();
            // The INVITED row is the control: for it the null IS the modelled state, and counting it would
            // make the check fire on every installation with an outstanding invitation.
            $this->seedIdentity(passwordHash: null, status: 'INVITED');

            $this->assertSame($before, $this->storedIdentities->admittedIdentitiesWithoutACredential());

            $this->seedIdentity(passwordHash: null);

            $this->assertSame($before + 1, $this->storedIdentities->admittedIdentitiesWithoutACredential());
        });
    }

    private function seedIdentity(
        ?string $passwordHash = 'hashed-password-placeholder',
        string $status = 'ACTIVE',
    ): void {
        // Raw DBAL and not the aggregate: every shape under test is one the writer refuses to produce, which
        // is precisely why the reads bypass hydration.
        $this->connection->executeStatement(
            'INSERT INTO identity_user '
            . '(id, email, password_hash, status, failed_attempts, created_at, updated_at) '
            . 'VALUES (CAST(:id AS UUID), :email, :hash, :status, 0, NOW(), NOW())',
            [
                'id' => Uuid::generate(),
                'email' => \sprintf('integrity-%s@erpify.test', Uuid::generate()),
                'hash' => $passwordHash,
                'status' => $status,
            ],
        );
    }

    /**
     * @param callable(): void $testBody
     */
    private function inRolledBackTransaction(callable $testBody): void
    {
        $this->entityManager->clear();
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
