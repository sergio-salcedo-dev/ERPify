<?php

declare(strict_types=1);

namespace Erpify\Iam\Identity\Infrastructure\Persistence\Doctrine;

use DateTimeImmutable;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\LockMode;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Query;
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
     * Only a row read from here is saved, so it is already managed and the write is the flush alone. A row that is not
     * managed (cleared, detached by {@see remove()}, or never read) would be flushed as nothing, losing its backoff in
     * silence, so it is refused instead of persisted as new.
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

    /**
     * The turns are a window function, which DQL has none of, so the ids are read first and the rows by them. A row an
     * erasure deleted between the two reads is simply not there.
     */
    #[Override]
    public function due(DateTimeImmutable $now, int $limit): array
    {
        $ids = $this->entityManager->getConnection()->fetchFirstColumn(
            'SELECT id FROM (SELECT id, next_attempt_at, ROW_NUMBER() OVER ('
            . 'PARTITION BY organization_id ORDER BY next_attempt_at, id) AS turn '
            . 'FROM identity_owed_administrator_alert '
            . 'WHERE organization_id IS NOT NULL AND next_attempt_at <= :now AND kind IN (:kinds)) due '
            . 'ORDER BY turn, next_attempt_at, id LIMIT :limit',
            ['now' => $now, 'kinds' => self::kindsKnown(), 'limit' => $limit],
            ['now' => Types::DATETIME_IMMUTABLE, 'kinds' => ArrayParameterType::STRING, 'limit' => Types::INTEGER],
        );

        if ([] === $ids) {
            return [];
        }

        /** @phpstan-var list<OwedAdministratorAlert> $alerts */
        $alerts = $this->ofTheKindsKnown()
            ->andWhere('a.id IN (:ids)')
            ->setParameter('ids', $ids, ArrayParameterType::STRING)
            ->getQuery()
            ->getResult()
        ;
        \usort(
            $alerts,
            static fn (OwedAdministratorAlert $left, OwedAdministratorAlert $right): int => \array_search(
                $left->getId(),
                $ids,
                true,
            ) <=> \array_search($right->getId(), $ids, true),
        );

        return $alerts;
    }

    #[Override]
    public function dueOfNoOrganization(DateTimeImmutable $now, int $limit): array
    {
        /** @phpstan-var list<OwedAdministratorAlert> */
        return $this->ofTheKindsKnown()
            ->andWhere('a.organizationId IS NULL')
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
    public function refreshForUpdate(OwedAdministratorAlert $alert): ?OwedAdministratorAlert
    {
        return $this->held($this->entityManager->createQueryBuilder()
            ->select('a')
            ->from(OwedAdministratorAlert::class, 'a')
            ->where('a.id = :id')
            ->setParameter('id', $alert->getId()));
    }

    #[Override]
    public function ofLockoutsForUpdate(string $userId, string $organizationId): ?OwedAdministratorAlert
    {
        return $this->held($this->entityManager->createQueryBuilder()
            ->select('a')
            ->from(OwedAdministratorAlert::class, 'a')
            ->where('a.userId = :userId')
            ->andWhere('a.organizationId = :organizationId')
            ->andWhere('a.kind = :kind')
            ->setParameter('userId', \strtolower($userId))
            ->setParameter('organizationId', \strtolower($organizationId))
            ->setParameter('kind', AdministratorAlertKind::SignInLock->value)
            ->orderBy('a.createdAt', NativeSortDirection::Ascending)
            ->addOrderBy('a.id', NativeSortDirection::Ascending)
            ->setMaxResults(1));
    }

    #[Override]
    public function deleteAllForUser(string $userId, ?string $organizationId = null): int
    {
        $delete = $this->entityManager->createQueryBuilder()
            ->delete(OwedAdministratorAlert::class, 'a')
            ->where('a.userId = :userId')
            ->setParameter('userId', \strtolower($userId))
        ;

        if (null !== $organizationId) {
            $delete->andWhere('a.organizationId = :organizationId')->setParameter('organizationId', $organizationId);
        }

        return AffectedRows::from($delete->getQuery()->execute());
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
            ->setParameter('kinds', self::kindsKnown(), ArrayParameterType::STRING)
        ;
    }

    /** @return list<string> */
    private static function kindsKnown(): array
    {
        return \array_map(
            static fn (AdministratorAlertKind $kind): string => $kind->value,
            AdministratorAlertKind::cases(),
        );
    }

    /**
     * Re-read under the row's lock, so what another transaction committed while this one waited is what is decided on.
     */
    private function held(QueryBuilder $query): ?OwedAdministratorAlert
    {
        $alert = $query->getQuery()
            ->setLockMode(LockMode::PESSIMISTIC_WRITE)
            ->setHint(Query::HINT_REFRESH, true)
            ->getOneOrNullResult()
        ;

        return $alert instanceof OwedAdministratorAlert ? $alert : null;
    }
}
