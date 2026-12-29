<?php

declare(strict_types=1);

namespace Erpify\Shared\Images\Infrastructure\Persistence\Doctrine;

use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use Erpify\Shared\Images\Domain\DerivativeOrigin;
use Erpify\Shared\Images\Domain\Entity\Image;
use Erpify\Shared\Images\Domain\ImageId;
use Erpify\Shared\Images\Domain\Repository\ImageRepository;
use Erpify\Shared\Persistence\Domain\Exception\ConcurrentUniqueWrite;
use Erpify\Shared\Tenancy\Infrastructure\Dbal\RowSecurityOrganization;
use LogicException;
use Override;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;

/**
 * Image persistence by COMPOSITION: implements its domain port with an injected
 * {@see EntityManagerInterface}, never by inheriting an ORM base class.
 *
 * The flush is what makes the refused write catchable HERE. `DoctrineTransactionManager` translates
 * only retryable and referential failures, so a uniqueness violation left to surface at commit would
 * cross into the application layer as a raw driver exception — carrying, in its message, the value of
 * the key that collided. Translating it at this border is the same contract
 * {@see \Erpify\Backoffice\Bank\Infrastructure\Persistence\Doctrine\DoctrineBankRepository} keeps, and
 * {@see ConcurrentUniqueWrite} deliberately drops the driver's text rather than chaining it.
 *
 * A flush inside an open transaction synchronises without committing, so the surrounding
 * `TransactionManager::transactional()` remains the only thing that decides when the work becomes
 * durable.
 */
#[AsAlias(ImageRepository::class)]
final readonly class DoctrineImageRepository implements ImageRepository
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private RowSecurityOrganization $rowSecurity,
    ) {
    }

    #[Override]
    public function save(Image $image): void
    {
        $this->entityManager->persist($image);

        try {
            if (null !== $image->organizationId()) {
                $this->entityManager->flush();

                return;
            }

            $this->ensureNothingElseIsWaitingToBeWritten($image);
            $this->rowSecurity->actingForNobody($this->entityManager->flush(...));
        } catch (UniqueConstraintViolationException) {
            throw ConcurrentUniqueWrite::onWrite('image');
        }
    }

    #[Override]
    public function find(string $organizationId, ImageId $id): ?Image
    {
        $image = $this->entityManager->createQueryBuilder()
            ->select('i')
            ->from(Image::class, 'i')
            ->where('i.organizationId = :organizationId')
            ->andWhere('i.id = :id')
            ->setParameter('organizationId', $organizationId)
            ->setParameter('id', $id->toString())
            ->getQuery()
            ->getOneOrNullResult()
        ;

        return $image instanceof Image ? $image : null;
    }

    #[Override]
    public function findOfNobody(ImageId $id): ?Image
    {
        return $this->rowSecurity->provenBy(
            $id->toString(),
            fn (): ?Image => $this->entityManager->getRepository(Image::class)
                ->findOneBy(['id' => $id->toString(), 'organizationId' => null]),
        );
    }

    #[Override]
    public function findByOriginPart(string $organizationId, DerivativeOrigin $origin, int $part): ?Image
    {
        $image = $this->entityManager->createQueryBuilder()
            ->select('i')
            ->from(Image::class, 'i')
            ->where('i.organizationId = :organizationId')
            ->andWhere('i.originType = :type')
            ->andWhere('i.originId = :origin')
            ->andWhere('i.originPart = :part')
            ->setParameter('organizationId', $organizationId)
            ->setParameter('type', $origin->type)
            ->setParameter('origin', $origin->id)
            ->setParameter('part', $part)
            ->getQuery()
            ->getOneOrNullResult()
        ;

        return $image instanceof Image ? $image : null;
    }

    #[Override]
    public function idsByOrigin(
        string $organizationId,
        DerivativeOrigin $origin,
        int $limit,
        ?ImageId $after = null,
    ): array {
        $parameters = [
            'organization_id' => $organizationId,
            'type' => $origin->type,
            'id' => $origin->id,
            'limit' => $limit,
        ];
        $afterClause = '';

        if ($after instanceof ImageId) {
            $parameters['after'] = $after->toString();
            $afterClause = ' AND id > CAST(:after AS UUID)';
        }

        /** @var list<string> $ids */
        $ids = $this->entityManager->getConnection()->fetchFirstColumn(
            'SELECT id FROM image WHERE organization_id = :organization_id AND origin_type = :type '
            . 'AND origin_id = CAST(:id AS UUID)' . $afterClause . ' ORDER BY id LIMIT :limit',
            $parameters,
            ['limit' => Types::INTEGER],
        );

        return \array_map(ImageId::fromString(...), $ids);
    }

    /**
     * A flush writes everything the unit of work holds, and while the connection acts for nobody the policy of an
     * organization's table hides the row an `UPDATE` is for: it changes none, and nothing says so.
     *
     * @throws LogicException when the flush would write anything besides the image
     */
    private function ensureNothingElseIsWaitingToBeWritten(Image $image): void
    {
        $unitOfWork = $this->entityManager->getUnitOfWork();
        $unitOfWork->computeChangeSets();

        if (
            [$image] !== \array_values($unitOfWork->getScheduledEntityInsertions())
            || [] !== $unitOfWork->getScheduledEntityUpdates()
            || [] !== $unitOfWork->getScheduledEntityDeletions()
        ) {
            throw new LogicException(
                'An image of nobody is written alone, before anything of an organization changes.',
            );
        }
    }
}
