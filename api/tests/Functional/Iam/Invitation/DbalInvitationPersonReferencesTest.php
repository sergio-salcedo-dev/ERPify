<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Iam\Invitation;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Erpify\Iam\Invitation\Domain\Entity\Invitation;
use Erpify\Iam\Invitation\Infrastructure\Persistence\Doctrine\DbalInvitationPersonReferences;
use Erpify\Shared\Uuid\Domain\Uuid;
use Erpify\Tests\Functional\AssertsKeysetPagedIds;
use Erpify\Tests\Functional\SeatsAnOrganization;
use Erpify\Tests\Support\Database\OwnerConnection;
use Erpify\Tests\Unit\Iam\Invitation\Domain\Entity\Mother\InvitationMother;
use Override;
use PHPUnit\Framework\Attributes\CoversClass;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Proves the person-reference source against REAL Postgres: the read hits `iam_invitation.invited_user_id`,
 * and its `DISTINCT` is load-bearing because a person can be invited repeatedly.
 *
 * The seeded rows are asserted to exist first; ids are per-run and asserted by containment against a shared
 * dev database; the test runs inside a rolled-back transaction.
 *
 * @internal
 */
#[CoversClass(DbalInvitationPersonReferences::class)]
final class DbalInvitationPersonReferencesTest extends KernelTestCase
{
    use AssertsKeysetPagedIds;
    use SeatsAnOrganization;

    private EntityManagerInterface $entityManager;

    private Connection $connection;

    #[Override]
    protected function setUp(): void
    {
        self::bootKernel();

        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $this->assertInstanceOf(EntityManagerInterface::class, $entityManager);
        // The source reads every organization's rows, on a connection no policy holds.
        $this->entityManager = OwnerConnection::entityManagerBeside($entityManager);
        $this->connection = $this->entityManager->getConnection();
        $this->seatOrganization();
    }

    public function testItReportsARepeatedlyInvitedPersonOnce(): void
    {
        $this->inRolledBackTransaction(function (): void {
            $invitedUserId = Uuid::generate();
            $this->seedInvitation($invitedUserId);
            $this->seedInvitation($invitedUserId);

            $count = $this->connection->fetchOne(
                'SELECT COUNT(*) FROM iam_invitation WHERE invited_user_id = CAST(:id AS UUID)',
                ['id' => $invitedUserId],
            );
            $this->assertIsNumeric($count);
            $this->assertSame(2, (int) $count, 'both invitations really exist');

            $ids = (new DbalInvitationPersonReferences($this->connection))->retainedPersonIds();

            // An operator must be handed one id to repair, not one per invitation ever addressed.
            $this->assertCount(1, \array_keys($ids, $invitedUserId, true), 'DISTINCT collapses the rows');
        });
    }

    /** Its id is one the register shows, and nobody has it: reported, it would read as a person not erased. */
    public function testAPendingInvitationNamesNobody(): void
    {
        $this->inRolledBackTransaction(function (): void {
            $pending = InvitationMother::pending(Uuid::generate());
            $this->entityManager->persist($pending);
            $this->entityManager->flush();

            $this->assertNotContains(
                $pending->invitedUserId(),
                (new DbalInvitationPersonReferences($this->connection))->retainedPersonIds(),
            );
        });
    }

    public function testItPagesThroughTheColumnOneIdAtATime(): void
    {
        $this->inRolledBackTransaction(function (): void {
            $seeded = [Uuid::generate(), Uuid::generate(), Uuid::generate()];

            foreach ($seeded as $invitedUserId) {
                $this->seedInvitation($invitedUserId);
            }

            $this->seedInvitation($seeded[1]);

            $this->assertKeysetPagedIds(
                $seeded,
                (new DbalInvitationPersonReferences($this->connection, 1))->retainedPersonIds(),
            );
        });
    }

    private function seedInvitation(string $invitedUserId): void
    {
        $invitation = InvitationMother::acceptedBy($invitedUserId, Uuid::generate());
        $this->entityManager->persist($invitation);
        $this->entityManager->flush();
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
