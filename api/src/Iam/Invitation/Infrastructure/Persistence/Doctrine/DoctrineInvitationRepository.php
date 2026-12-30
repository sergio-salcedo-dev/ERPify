<?php

declare(strict_types=1);

namespace Erpify\Iam\Invitation\Infrastructure\Persistence\Doctrine;

use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Query;
use Erpify\Iam\Invitation\Domain\Entity\Invitation;
use Erpify\Iam\Invitation\Domain\Enum\InvitationStatus;
use Erpify\Iam\Invitation\Domain\Repository\InvitationRepository;
use Erpify\Shared\Persistence\Infrastructure\AffectedRows;
use Erpify\Shared\Tenancy\Infrastructure\Dbal\EachOrganization;
use Erpify\Shared\Tenancy\Infrastructure\Dbal\RowSecurityOrganization;
use Override;
use SensitiveParameter;
use SortDirection as NativeSortDirection;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;

/**
 * Invitation persistence by COMPOSITION (injected {@see EntityManagerInterface}, no `ServiceEntityRepository`),
 * mirroring {@see \Erpify\Iam\Session\Infrastructure\Persistence\Doctrine\DoctrineSessionRepository}. Whoever holds a
 * link validates its selector as a UUID before calling {@see findByIdFresh()}, so the primary-key lookup never receives
 * a malformed id.
 */
#[AsAlias(InvitationRepository::class)]
final readonly class DoctrineInvitationRepository implements InvitationRepository
{
    private const string INVITED_USER_PREDICATE = 'i.invitedUserId = :userId';

    private const string ORGANIZATION_PREDICATE = 'i.organizationId = :organizationId';

    private const string PENDING_PREDICATE = 'i.status = :pending';

    public function __construct(
        private EntityManagerInterface $entityManager,
        private RowSecurityOrganization $rowSecurity,
        private EachOrganization $eachOrganization,
    ) {
    }

    #[Override]
    public function save(Invitation $invitation): void
    {
        $this->entityManager->persist($invitation);
        $this->entityManager->flush();
    }

    #[Override]
    public function findByIdFresh(string $id): ?Invitation
    {
        // A query, not `find()` + `refresh()`: `find()` answers from the unit of work without touching the table, and
        // `refresh()` of a row deleted since it was loaded leaves the in-memory entity standing. The refresh hint
        // makes the query overwrite a managed entity with what the row holds now, and an absent row answers null.
        $invitation = $this->rowSecurity->provenBy($id, fn (): mixed => $this->entityManager
            ->createQuery('SELECT i FROM ' . Invitation::class . ' i WHERE i.id = :id')
            ->setParameter('id', $id)
            ->setHint(Query::HINT_REFRESH, true)
            ->getOneOrNullResult());

        return $invitation instanceof Invitation ? $invitation : null;
    }

    #[Override]
    public function findByIdForUpdate(string $organizationId, string $id): ?Invitation
    {
        $invitation = $this->entityManager->createQueryBuilder()
            ->select('i')
            ->from(Invitation::class, 'i')
            ->where('i.id = :id')
            ->andWhere(self::ORGANIZATION_PREDICATE)
            ->setParameter('id', $id)
            ->setParameter('organizationId', $organizationId)
            ->getQuery()
            ->setLockMode(LockMode::PESSIMISTIC_WRITE)
            // The state decided on is the locked row's, not that of an instance this process loaded before the wait.
            ->setHint(Query::HINT_REFRESH, true)
            ->getOneOrNullResult()
        ;

        return $invitation instanceof Invitation ? $invitation : null;
    }

    #[Override]
    public function findSentByInvitedUserForUpdate(string $organizationId, string $userId): ?Invitation
    {
        $invitation = $this->entityManager->createQueryBuilder()
            ->select('i')
            ->from(Invitation::class, 'i')
            ->where(self::INVITED_USER_PREDICATE)
            ->andWhere(self::ORGANIZATION_PREDICATE)
            ->andWhere(self::PENDING_PREDICATE)
            ->setParameter('organizationId', $organizationId)
            ->setParameter('userId', $userId)
            ->setParameter('pending', InvitationStatus::SENT->value)
            ->getQuery()
            ->setLockMode(LockMode::PESSIMISTIC_WRITE)
            ->setHint(Query::HINT_REFRESH, true)
            ->getOneOrNullResult()
        ;

        return $invitation instanceof Invitation ? $invitation : null;
    }

    #[Override]
    public function pendingAddressShownBy(string $organizationId, string $userId): ?string
    {
        $address = $this->entityManager->createQueryBuilder()
            ->select('i.address')
            ->from(Invitation::class, 'i')
            ->where(self::INVITED_USER_PREDICATE)
            ->andWhere(self::ORGANIZATION_PREDICATE)
            ->andWhere(self::PENDING_PREDICATE)
            ->setParameter('organizationId', $organizationId)
            ->setParameter('userId', $userId)
            ->setParameter('pending', InvitationStatus::SENT->value)
            ->getQuery()
            ->getSingleColumnResult()[0] ?? null
        ;

        return \is_string($address) ? $address : null;
    }

    #[Override]
    public function pendingAddressShownAnywhereBy(string $userId): ?string
    {
        foreach ($this->organizationsThatInvited($userId) as $organizationId) {
            $address = $this->rowSecurity->actingFor(
                $organizationId,
                fn (): ?string => $this->pendingAddressShownBy($organizationId, $userId),
            );

            if (null !== $address) {
                return $address;
            }
        }

        return null;
    }

    /**
     * A directed bulk DELETE rather than load-then-remove: it spares a round trip per row, and the caller
     * needs the count, not the aggregates. `invited_user_id` is indexed, so the predicate is an index scan.
     *
     * **It acquires its rows through an ordered lock first.** A `DELETE` cannot carry `ORDER BY`, so on its own it
     * takes the subject's rows in whatever direction the plan walks them, and two erasures of one person could each
     * hold a row the other waits for. The lock read must therefore run inside the caller's transaction — outside one
     * Doctrine refuses it, which is the right failure: a lock released at the end of its own statement protects
     * nothing.
     */
    #[Override]
    public function deleteAllForInvitedUser(string $userId, ?string $organizationId = null): int
    {
        $deleted = 0;
        $organizationIds = null === $organizationId ? $this->organizationsThatInvited($userId) : [$organizationId];

        foreach ($organizationIds as $each) {
            $deleted += $this->rowSecurity->actingFor(
                $each,
                fn (): int => $this->deleteAllOf($each, $userId),
            );
        }

        return $deleted;
    }

    #[Override]
    public function deletePendingTo(string $organizationId, #[SensitiveParameter] string $address): int
    {
        return AffectedRows::from(
            $this->entityManager->createQueryBuilder()
                ->delete(Invitation::class, 'i')
                ->where('i.address = :address')
                ->andWhere(self::ORGANIZATION_PREDICATE)
                ->andWhere(self::PENDING_PREDICATE)
                ->setParameter('address', $address)
                ->setParameter('organizationId', $organizationId)
                ->setParameter('pending', InvitationStatus::SENT->value)
                ->getQuery()
                ->execute(),
        );
    }

    #[Override]
    public function deleteEveryPendingTo(#[SensitiveParameter] string $address): int
    {
        return $this->eachOrganization->sum(
            fn (string $organizationId): int => $this->deletePendingTo($organizationId, $address),
        );
    }

    /**
     * In ascending order, so two erasures reaching several organizations take them in the same one.
     *
     * @return list<string>
     */
    private function organizationsThatInvited(string $userId): array
    {
        /** @var list<string> */
        return $this->rowSecurity->provenBy($userId, fn (): mixed => $this->entityManager->createQueryBuilder()
            ->select('DISTINCT i.organizationId')
            ->from(Invitation::class, 'i')
            ->where(self::INVITED_USER_PREDICATE)
            ->orderBy('i.organizationId', NativeSortDirection::Ascending)
            ->setParameter('userId', $userId)
            ->getQuery()
            ->getSingleColumnResult());
    }

    private function deleteAllOf(string $organizationId, string $userId): int
    {
        $this->lockInvitedUserRowsInIdOrder($organizationId, $userId);

        return AffectedRows::from(
            $this->entityManager->createQueryBuilder()
                ->delete(Invitation::class, 'i')
                ->where(self::INVITED_USER_PREDICATE)
                ->andWhere(self::ORGANIZATION_PREDICATE)
                ->setParameter('userId', $userId)
                ->setParameter('organizationId', $organizationId)
                ->getQuery()
                ->execute(),
        );
    }

    /**
     * Ids only, and the result is discarded: nothing here wants the aggregates, only the order in which their
     * rows are taken. Unfiltered by status, because the delete that follows is unfiltered too — locking a
     * narrower set than the one being deleted would leave the difference to the plan again.
     */
    private function lockInvitedUserRowsInIdOrder(string $organizationId, string $userId): void
    {
        $this->entityManager->createQueryBuilder()
            ->select('i.id')
            ->from(Invitation::class, 'i')
            ->where(self::INVITED_USER_PREDICATE)
            ->andWhere(self::ORGANIZATION_PREDICATE)
            ->setParameter('organizationId', $organizationId)
            ->orderBy('i.id', NativeSortDirection::Ascending)
            ->setParameter('userId', $userId)
            ->getQuery()
            ->setLockMode(LockMode::PESSIMISTIC_WRITE)
            ->getResult()
        ;
    }
}
