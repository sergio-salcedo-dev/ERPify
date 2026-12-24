<?php

declare(strict_types=1);

namespace Erpify\Iam\Preferences\Infrastructure\Persistence\Doctrine;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use Erpify\Iam\Preferences\Domain\Entity\UserPreferences;
use Erpify\Iam\Preferences\Domain\Repository\UserPreferencesRepository;
use Erpify\Shared\Persistence\Infrastructure\AffectedRows;
use Override;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;

#[AsAlias(UserPreferencesRepository::class)]
final readonly class DoctrineUserPreferencesRepository implements UserPreferencesRepository
{
    /**
     * One statement, so the first write of a person cannot lose a race for the unique `user_id`: a second
     * writer updates the row the first one created instead of failing on it. `id` and `created_at` are
     * deliberately absent from the update list, which keeps the row's identity that of its first insert.
     */
    private const string UPSERT = <<<'SQL'
        INSERT INTO iam_user_preferences (id, user_id, theme, created_at, updated_at)
        VALUES (:id, :userId, :theme, :createdAt, :updatedAt)
        ON CONFLICT (user_id) DO UPDATE SET theme = EXCLUDED.theme, updated_at = EXCLUDED.updated_at
        SQL;

    public function __construct(
        private EntityManagerInterface $entityManager,
    ) {
    }

    #[Override]
    public function findByUserId(string $userId): ?UserPreferences
    {
        return $this->entityManager->getRepository(UserPreferences::class)
            ->findOneBy(['userId' => \strtolower($userId)])
        ;
    }

    #[Override]
    public function save(UserPreferences $preferences): void
    {
        $this->entityManager->getConnection()->executeStatement(
            self::UPSERT,
            [
                'id' => $preferences->getId(),
                'userId' => $preferences->userId(),
                'theme' => $preferences->theme()->value,
                'createdAt' => $preferences->getCreatedAt(),
                'updatedAt' => $preferences->getUpdatedAt(),
            ],
            [
                'createdAt' => Types::DATETIME_IMMUTABLE,
                'updatedAt' => Types::DATETIME_IMMUTABLE,
            ],
        );
    }

    #[Override]
    public function deleteForUser(string $userId): int
    {
        $affected = $this->entityManager->createQueryBuilder()
            ->delete(UserPreferences::class, 'p')
            ->where('p.userId = :userId')
            ->setParameter('userId', \strtolower($userId))
            ->getQuery()
            ->execute()
        ;

        return AffectedRows::from($affected);
    }
}
