<?php

declare(strict_types=1);

namespace Erpify\Iam\Identity\Infrastructure\Persistence\Doctrine;

use Doctrine\ORM\EntityManagerInterface;
use Erpify\Iam\Identity\Application\OrganizationPeople;
use Erpify\Iam\Identity\Domain\Email;
use Erpify\Iam\Identity\Domain\Exception\UserNotFound;
use Erpify\Iam\Identity\Domain\Projection\UserRow;
use Erpify\Shared\Tenancy\Application\TenantContext;
use Erpify\Shared\Uuid\Domain\Uuid;
use Override;
use SensitiveParameter;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;

/**
 * One person of the register, read from the same view the list pages over, so the two never disagree about who is in it
 * or what they are.
 */
#[AsAlias(OrganizationPeople::class)]
final readonly class DoctrineOrganizationPeople implements OrganizationPeople
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private TenantContext $tenant,
    ) {
    }

    #[Override]
    public function ensureIncludes(string $userId): void
    {
        $this->get($userId);
    }

    #[Override]
    public function get(string $userId): UserRow
    {
        Uuid::ensure($userId);

        $row = $this->entityManager->createQueryBuilder()
            ->select(UserRowSelect::from('p'))
            ->from(OrganizationPerson::class, 'p')
            ->where('p.organizationId = :organizationId AND p.id = :userId')
            ->setParameter('organizationId', $this->tenant->organizationId())
            ->setParameter('userId', $userId)
            ->getQuery()
            ->getOneOrNullResult()
        ;

        return $row instanceof UserRow ? $row : throw UserNotFound::withId($userId);
    }

    #[Override]
    public function includesAddress(#[SensitiveParameter] Email $address): bool
    {
        return 0 < (int) $this->entityManager->createQueryBuilder()
            ->select('COUNT(p.id)')
            ->from(OrganizationPerson::class, 'p')
            ->where('p.organizationId = :organizationId AND p.email = :address')
            ->setParameter('organizationId', $this->tenant->organizationId())
            ->setParameter('address', $address->toString())
            ->getQuery()
            ->getSingleScalarResult()
        ;
    }
}
