<?php

declare(strict_types=1);

namespace Erpify\Organization\Membership\Infrastructure\Persistence\Doctrine;

use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\NonUniqueResultException;
use Doctrine\ORM\Query;
use Erpify\Organization\Membership\Domain\Entity\Membership;
use Erpify\Organization\Membership\Domain\Enum\MembershipStatus;
use Erpify\Organization\Membership\Domain\Exception\MembershipCardinalityViolated;
use Erpify\Organization\Membership\Domain\Exception\UserAlreadyMember;
use Erpify\Organization\Membership\Domain\MembershipStanding;
use Erpify\Organization\Membership\Domain\Repository\MembershipRepository;
use Erpify\Shared\Access\Domain\Role;
use Erpify\Shared\Persistence\Infrastructure\AffectedRows;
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
     * Translates the `user_id` UNIQUE breach into the domain {@see UserAlreadyMember} — the backstop for the
     * grant-duplicate race the application-level pre-check cannot close (two concurrent grants both pass the
     * "already a member?" read, then collide on INSERT). Mirroring how the session adapter maps a DBAL failure
     * to its domain exception, this keeps DBAL confined to Infrastructure while the caller sees one meaning.
     *
     * @throws UserAlreadyMember when the user already has a membership (unique-constraint violation)
     */
    #[Override]
    public function save(Membership $membership): void
    {
        try {
            $this->rowSecurity->actingFor($membership->organizationId(), function () use ($membership): void {
                $this->entityManager->persist($membership);
                $this->entityManager->flush();
            });
        } catch (UniqueConstraintViolationException) {
            throw new UserAlreadyMember($membership->userId());
        }
    }

    #[Override]
    public function remove(Membership $membership): void
    {
        $this->entityManager->remove($membership);
        $this->entityManager->flush();
    }

    #[Override]
    public function deleteAllForUser(string $userId): int
    {
        $deleted = 0;

        foreach ($this->organizationsOf($userId) as $organizationId) {
            $deleted += AffectedRows::from($this->rowSecurity->actingFor(
                $organizationId,
                fn (): mixed => $this->entityManager->createQueryBuilder()
                    ->delete(Membership::class, 'm')
                    ->where(self::THE_MEMBERSHIP)
                    ->setParameter('userId', $userId)
                    ->setParameter('organizationId', $organizationId)
                    ->getQuery()
                    ->execute(),
            ));
        }

        return $deleted;
    }

    /**
     * Unbounded and unordered on purpose. `findOneBy()` adds `LIMIT 1`, which turns a second row into a
     * silent pick of whichever the scan meets first; reading every match is what lets the ORM see the
     * second one and refuse.
     *
     * @throws MembershipCardinalityViolated when the user resolves to more than one membership
     */
    #[Override]
    public function findByUserId(string $userId): ?Membership
    {
        try {
            $membership = $this->rowSecurity->provenBy(
                $userId,
                fn (): mixed => $this->entityManager->createQueryBuilder()
                    ->select('m')
                    ->from(Membership::class, 'm')
                    ->where(self::OF_THE_PERSON)
                    ->setParameter('userId', $userId)
                    ->getQuery()
                    ->getOneOrNullResult(),
            );
        } catch (NonUniqueResultException $nonUniqueResultException) {
            throw MembershipCardinalityViolated::severalForOneUser($nonUniqueResultException);
        }

        \assert(null === $membership || $membership instanceof Membership);

        return $membership;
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
