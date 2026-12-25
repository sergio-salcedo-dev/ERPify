<?php

declare(strict_types=1);

namespace Erpify\Iam\Preferences\Infrastructure\Persistence\Doctrine;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Query;
use Doctrine\ORM\Query\ResultSetMappingBuilder;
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
     * Each preference is merged here, against the row as it is when the statement holds it: an undecided one
     * keeps the stored value, so two writers choosing different preferences at once lose neither.
     *
     * The stamp is decided here and not copied from the instance, which knows nothing of the row: it stays
     * when every stored preference stays, and otherwise moves to this write's instant unless the row already
     * carries a later one.
     */
    private const string UPSERT = <<<'SQL'
        INSERT INTO iam_user_preferences AS stored (id, user_id, theme, language, created_at, updated_at)
        VALUES (:id, :userId, :theme, :language, :createdAt, :updatedAt)
        ON CONFLICT (user_id) DO UPDATE SET
            theme = COALESCE(EXCLUDED.theme, stored.theme),
            language = COALESCE(EXCLUDED.language, stored.language),
            updated_at = CASE
                WHEN COALESCE(EXCLUDED.theme, stored.theme) IS NOT DISTINCT FROM stored.theme
                    AND COALESCE(EXCLUDED.language, stored.language) IS NOT DISTINCT FROM stored.language
                    THEN stored.updated_at
                ELSE GREATEST(stored.updated_at, :now)
            END
        RETURNING %s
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
    public function save(UserPreferences $chosen): UserPreferences
    {
        $row = new ResultSetMappingBuilder($this->entityManager);
        $row->addRootEntityFromClassMetadata(UserPreferences::class, 'stored');

        $stored = $this->entityManager
            ->createNativeQuery(\sprintf(self::UPSERT, $row->generateSelectClause()), $row)
            // A copy the request loaded earlier would otherwise be handed back as it was before this write.
            ->setHint(Query::HINT_REFRESH, true)
            ->setParameters([
                'id' => $chosen->getId(),
                'userId' => $chosen->userId(),
                'theme' => $chosen->theme()?->value,
                'language' => $chosen->language()?->value,
            ])
            ->setParameter('createdAt', $chosen->getCreatedAt(), Types::DATETIME_IMMUTABLE)
            ->setParameter('updatedAt', $chosen->getUpdatedAt(), Types::DATETIME_IMMUTABLE)
            ->setParameter('now', $this->clock->now(), Types::DATETIME_IMMUTABLE)
            ->getSingleResult()
        ;
        \assert($stored instanceof UserPreferences);

        return $stored;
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
