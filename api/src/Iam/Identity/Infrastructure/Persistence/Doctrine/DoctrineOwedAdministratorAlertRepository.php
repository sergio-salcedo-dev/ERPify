<?php

declare(strict_types=1);

namespace Erpify\Iam\Identity\Infrastructure\Persistence\Doctrine;

use DateTimeImmutable;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\QueryBuilder;
use Erpify\Iam\Identity\Domain\Entity\OwedAdministratorAlert;
use Erpify\Iam\Identity\Domain\Enum\AdministratorAlertKind;
use Erpify\Iam\Identity\Domain\Repository\OwedAdministratorAlertRepository;
use Erpify\Shared\Persistence\Infrastructure\AffectedRows;
use LogicException;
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

    /**
     * Only a row {@see due()} or {@see oldest()} returned is saved, so it is already managed and the write is the
     * flush alone. A row that is not managed (cleared, detached by {@see remove()}, or never read)
     * would be flushed as nothing, losing its backoff in silence, so it is refused instead of persisted as new.
     */
    #[Override]
    public function save(OwedAdministratorAlert $alert): void
    {
        if (!$this->entityManager->contains($alert)) {
            throw new LogicException('Only an owed alert read from here and still managed can be saved.');
        }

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
        return $this->ofTheKindsKnown()
            ->andWhere('a.nextAttemptAt <= :now')
            ->setParameter('now', $now, 'datetime_immutable')
            ->orderBy('a.nextAttemptAt', NativeSortDirection::Ascending)
            ->addOrderBy('a.id', NativeSortDirection::Ascending)
            ->setMaxResults($limit)
            ->getQuery()
            ->getResult()
        ;
    }

    #[Override]
    public function oldest(): ?OwedAdministratorAlert
    {
        /** @phpstan-var OwedAdministratorAlert|null */
        return $this->ofTheKindsKnown()
            ->orderBy('a.createdAt', NativeSortDirection::Ascending)
            ->addOrderBy('a.id', NativeSortDirection::Ascending)
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult()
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

    /**
     * Only the kinds this release knows. `kind` hydrates into {@see AdministratorAlertKind}, and a value outside it —
     * a row a later release wrote, read by this one after a rollback — would make the hydration of the whole batch
     * throw, on every tick, for every row behind it. Filtered here instead, such a row waits, still owed, for the
     * release that knows it; the erasure and the detective source read it by `user_id` whatever its kind.
     */
    private function ofTheKindsKnown(): QueryBuilder
    {
        return $this->entityManager->createQueryBuilder()
            ->select('a')
            ->from(OwedAdministratorAlert::class, 'a')
            ->where('a.kind IN (:kinds)')
            ->setParameter(
                'kinds',
                \array_map(
                    static fn (AdministratorAlertKind $kind): string => $kind->value,
                    AdministratorAlertKind::cases(),
                ),
                ArrayParameterType::STRING,
            )
        ;
    }
}
