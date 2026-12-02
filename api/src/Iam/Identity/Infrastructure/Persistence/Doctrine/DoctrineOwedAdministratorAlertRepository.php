<?php

declare(strict_types=1);

namespace Erpify\Iam\Identity\Infrastructure\Persistence\Doctrine;

use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use Erpify\Iam\Identity\Domain\Entity\OwedAdministratorAlert;
use Erpify\Iam\Identity\Domain\Repository\OwedAdministratorAlertRepository;
use Erpify\Shared\Persistence\Infrastructure\AffectedRows;
use Override;
use SortDirection as NativeSortDirection;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;

/**
 * {@see OwedAdministratorAlertRepository} through the ORM. The table holds the alerts not yet delivered, so it is
 * bounded by the acts that owe them and by how long the mailer has been failing, never by history.
 */
#[AsAlias(OwedAdministratorAlertRepository::class)]
final readonly class DoctrineOwedAdministratorAlertRepository implements OwedAdministratorAlertRepository
{
    public function __construct(private EntityManagerInterface $entityManager)
    {
    }

    #[Override]
    public function owe(OwedAdministratorAlert $alert): void
    {
        $this->entityManager->persist($alert);
        $this->entityManager->flush();
    }

    #[Override]
    public function save(OwedAdministratorAlert $alert): void
    {
        $this->entityManager->persist($alert);
        $this->entityManager->flush();
    }

    /**
     * A statement on the id rather than a managed removal: an erasure may have deleted the row since it was read,
     * and a delete that matches nothing is the answer wanted then.
     */
    #[Override]
    public function remove(OwedAdministratorAlert $alert): void
    {
        $this->entityManager->createQueryBuilder()
            ->delete(OwedAdministratorAlert::class, 'a')
            ->where('a.id = :id')
            ->setParameter('id', $alert->getId())
            ->getQuery()
            ->execute()
        ;

        $this->entityManager->detach($alert);
    }

    #[Override]
    public function due(DateTimeImmutable $now, int $limit): array
    {
        /** @phpstan-var list<OwedAdministratorAlert> */
        return $this->entityManager->createQueryBuilder()
            ->select('a')
            ->from(OwedAdministratorAlert::class, 'a')
            ->where('a.nextAttemptAt <= :now')
            ->setParameter('now', $now, 'datetime_immutable')
            ->orderBy('a.nextAttemptAt', NativeSortDirection::Ascending)
            ->addOrderBy('a.id', NativeSortDirection::Ascending)
            ->setMaxResults($limit)
            ->getQuery()
            ->getResult()
        ;
    }

    #[Override]
    public function deleteAllForUser(string $userId): int
    {
        $affected = $this->entityManager->createQueryBuilder()
            ->delete(OwedAdministratorAlert::class, 'a')
            ->where('a.userId = :userId')
            ->setParameter('userId', \strtolower($userId))
            ->getQuery()
            ->execute()
        ;

        return AffectedRows::from($affected);
    }
}
