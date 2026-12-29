<?php

declare(strict_types=1);

namespace Erpify\Organization\Organization\Infrastructure\Persistence\Doctrine;

use Doctrine\ORM\EntityManagerInterface;
use Erpify\Organization\Organization\Domain\Entity\Organization;
use Erpify\Organization\Organization\Domain\Repository\OrganizationRepository;
use LogicException;
use Override;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;

/**
 * Organization persistence by COMPOSITION: implements its domain port with an injected
 * {@see EntityManagerInterface} — no `ServiceEntityRepository` inheritance.
 */
#[AsAlias(OrganizationRepository::class)]
final readonly class DoctrineOrganizationRepository implements OrganizationRepository
{
    public function __construct(private EntityManagerInterface $entityManager)
    {
    }

    #[Override]
    public function save(Organization $organization): void
    {
        $this->entityManager->persist($organization);
        $this->entityManager->flush();
    }

    #[Override]
    public function findById(string $id): ?Organization
    {
        return $this->entityManager->find(Organization::class, $id);
    }

    #[Override]
    public function findTheOnlyOne(): ?Organization
    {
        $found = $this->entityManager->getRepository(Organization::class)->findBy([], limit: 2);

        if (\count($found) > 1) {
            throw new LogicException('The installation holds several organizations, so none of them is the only one.');
        }

        return $found[0] ?? null;
    }

    #[Override]
    public function count(): int
    {
        return $this->entityManager->getRepository(Organization::class)->count();
    }

    #[Override]
    public function holdNames(): void
    {
        $this->entityManager->getConnection()->executeStatement(
            "SELECT pg_advisory_xact_lock(hashtextextended('organization-names', 0))",
        );
    }

    #[Override]
    public function names(): array
    {
        /** @var list<string> $names */
        $names = $this->entityManager->getConnection()->fetchFirstColumn('SELECT name FROM organization');

        return $names;
    }
}
