<?php

declare(strict_types=1);

namespace Erpify\Iam\Preferences\Infrastructure\Persistence\Doctrine;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use Erpify\Iam\Preferences\Domain\Entity\UserPreferences;
use Erpify\Iam\Preferences\Domain\Repository\UserPreferencesRepository;
use Erpify\Shared\Clock\Domain\Clock;
use Erpify\Shared\Persistence\Infrastructure\AffectedRows;
use Override;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;

#[AsAlias(UserPreferencesRepository::class)]
final readonly class DoctrineUserPreferencesRepository implements UserPreferencesRepository
{
    /**
     * One statement, so the first write of a person cannot lose a race for the unique `user_id`: a second
     * writer updates the row the first one created instead of failing on it. `id` and `created_at` are absent
     * from the update list, which keeps the row's identity that of its first insert.
     *
     * The stamp is decided here and not copied from the instance, which may have been read before another
     * writer changed the row: it stays when the stored theme stays, and otherwise moves to this write's
     * instant unless the row already carries a later one.
     */
    private const string UPSERT = <<<'SQL'
        INSERT INTO iam_user_preferences AS stored (id, user_id, theme, created_at, updated_at)
        VALUES (:id, :userId, :theme, :createdAt, :updatedAt)
        ON CONFLICT (user_id) DO UPDATE SET
            theme = EXCLUDED.theme,
            updated_at = CASE
                WHEN stored.theme = EXCLUDED.theme THEN stored.updated_at
                ELSE GREATEST(stored.updated_at, :now)
            END
        SQL;

    public function __construct(
        private EntityManagerInterface $entityManager,
        private Clock $clock,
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
                'now' => $this->clock->now(),
            ],
            [
                'createdAt' => Types::DATETIME_IMMUTABLE,
                'updatedAt' => Types::DATETIME_IMMUTABLE,
                'now' => Types::DATETIME_IMMUTABLE,
            ],
        );

        // The statement above is the whole write. An instance the ORM loaded would otherwise still look
        // changed to it, and the next flush of the request would write the same row again.
        $this->entityManager->detach($preferences);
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
