<?php

declare(strict_types=1);

namespace Erpify\Organization\Membership\Infrastructure\Persistence\Doctrine;

use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Query;
use Erpify\Organization\Membership\Domain\Entity\Membership;
use Erpify\Organization\Membership\Domain\Enum\MembershipStatus;
use Erpify\Organization\Membership\Domain\Exception\UserAlreadyMember;
use Erpify\Organization\Membership\Domain\MembershipStanding;
use Erpify\Organization\Membership\Domain\Repository\MembershipRepository;
use Erpify\Shared\Access\Domain\Role;
use Erpify\Shared\Persistence\Infrastructure\AffectedRows;
use Erpify\Shared\Persistence\Infrastructure\ViolatedUniqueConstraint;
use Erpify\Shared\Tenancy\Infrastructure\Dbal\RowSecurityOrganization;
use Override;
use SortDirection as NativeSortDirection;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;

/**
 * Membership persistence by COMPOSITION: implements its domain port with an injected
 * {@see EntityManagerInterface} — no `ServiceEntityRepository` inheritance.
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects") one adapter for every read of the port, each with its own type
 */
#[AsAlias(MembershipRepository::class)]
final readonly class DoctrineMembershipRepository implements MembershipRepository
{
    private const string OF_THE_PERSON = 'm.userId = :userId';

    private const string THE_MEMBERSHIP = 'm.userId = :userId AND m.organizationId = :organizationId';

    public function __construct(
        private EntityManagerInterface $entityManager,
        private RowSecurityOrganization $rowSecurity,
    ) {
    }

    /**
     * Translates the breach of one membership per person and organization into the domain {@see UserAlreadyMember}: the
     * backstop for two concurrent grants that both read "not a member yet". Any other unique is a defect and is raised
     * as it came.
     */
    #[Override]
    public function save(Membership $membership): void
    {
        try {
            $this->rowSecurity->actingFor($membership->organizationId(), function () use ($membership): void {
                $this->entityManager->persist($membership);
                $this->entityManager->flush();
            });
        } catch (UniqueConstraintViolationException $violation) {
            throw ViolatedUniqueConstraint::is($violation, Membership::ONE_PER_ORGANIZATION)
                ? new UserAlreadyMember($membership->userId())
                : $violation;
        }
    }

    #[Override]
    public function remove(Membership $membership): void
    {
        $this->entityManager->remove($membership);
        $this->entityManager->flush();
    }

    #[Override]
    public function deleteAllForUser(string $userId, ?string $organizationId = null): int
    {
        $deleted = 0;

        foreach (null === $organizationId ? $this->organizationsOf($userId) : [$organizationId] as $each) {
            $deleted += AffectedRows::from($this->rowSecurity->actingFor(
                $each,
                fn (): mixed => $this->entityManager->createQueryBuilder()
                    ->delete(Membership::class, 'm')
                    ->where(self::THE_MEMBERSHIP)
                    ->setParameter('userId', $userId)
                    ->setParameter('organizationId', $each)
                    ->getQuery()
                    ->execute(),
            ));
        }

        return $deleted;
    }

    #[Override]
    public function includes(string $organizationId, string $userId): bool
    {
        return [] !== $this->entityManager->createQueryBuilder()
            ->select('m.id')
            ->from(Membership::class, 'm')
            ->where(self::THE_MEMBERSHIP)
            ->setParameter('organizationId', $organizationId)
            ->setParameter('userId', $userId)
            ->setMaxResults(1)
            ->getQuery()
            ->getSingleColumnResult()
        ;
    }

    #[Override]
    public function findInForUpdate(string $organizationId, string $userId): ?Membership
    {
        $membership = $this->entityManager->createQueryBuilder()
            ->select('m')
            ->from(Membership::class, 'm')
            ->where(self::THE_MEMBERSHIP)
            ->setParameter('organizationId', $organizationId)
            ->setParameter('userId', $userId)
            ->getQuery()
            ->setLockMode(LockMode::PESSIMISTIC_WRITE)
            ->setHint(Query::HINT_REFRESH, true)
            ->getOneOrNullResult()
        ;

        \assert(null === $membership || $membership instanceof Membership);

        return $membership;
    }

    #[Override]
    public function standingsOf(string $userId): array
    {
        /** @var list<array{organizationId: string, status: MembershipStatus, roles: array<mixed>}> $rows */
        $rows = $this->rowSecurity->provenBy(
            $userId,
            fn (): mixed => $this->entityManager->createQueryBuilder()
                ->select('m.organizationId', 'm.status', 'm.roles')
                ->from(Membership::class, 'm')
                ->where(self::OF_THE_PERSON)
                ->orderBy('m.organizationId', NativeSortDirection::Ascending)
                ->setParameter('userId', $userId)
                ->getQuery()
                ->getArrayResult(),
        );

        $standings = [];

        foreach ($rows as ['organizationId' => $organizationId, 'status' => $status, 'roles' => $roles]) {
            $standings[\strtolower($organizationId)] = MembershipStanding::fromStored($status, $roles);
        }

        return $standings;
    }

    #[Override]
    public function administratorsOf(string $organizationId): array
    {
        $ids = $this->entityManager->getConnection()->fetchFirstColumn(
            <<<'SQL'
                SELECT m.user_id
                FROM membership m
                WHERE m.organization_id = CAST(:organizationId AS uuid)
                  AND m.status = :active
                  AND CAST(m.roles AS jsonb) @> CAST(:administrator AS jsonb)
                ORDER BY m.user_id
                SQL,
            [
                'organizationId' => $organizationId,
                'active' => MembershipStatus::ACTIVE->value,
                'administrator' => \json_encode([Role::ADMIN->value], JSON_THROW_ON_ERROR),
            ],
        );

        return \array_values(\array_filter($ids, \is_string(...)));
    }

    /**
     * @return list<string>
     */
    private function organizationsOf(string $userId): array
    {
        /** @var list<string> */
        return $this->rowSecurity->provenBy(
            $userId,
            fn (): mixed => $this->entityManager->createQueryBuilder()
                ->select('DISTINCT m.organizationId')
                ->from(Membership::class, 'm')
                ->where(self::OF_THE_PERSON)
                ->orderBy('m.organizationId', NativeSortDirection::Ascending)
                ->setParameter('userId', $userId)
                ->getQuery()
                ->getSingleColumnResult(),
        );
    }
}
