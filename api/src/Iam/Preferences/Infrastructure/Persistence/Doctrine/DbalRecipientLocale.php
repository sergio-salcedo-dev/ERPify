<?php

declare(strict_types=1);

namespace Erpify\Iam\Preferences\Infrastructure\Persistence\Doctrine;

use Doctrine\DBAL\Connection;
use Erpify\Shared\I18n\Application\RecipientLocale;
use Erpify\Shared\I18n\Domain\Locale;
use Override;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;

/**
 * {@see RecipientLocale} over `iam_user_preferences`: one column by primary key, asked of the database each time.
 *
 * Not through the repository, whose entity manager answers from the rows it already holds: a worker that read a
 * person's preferences once would go on writing to them in that language after they changed it.
 */
#[AsAlias(RecipientLocale::class)]
final readonly class DbalRecipientLocale implements RecipientLocale
{
    public function __construct(private Connection $connection)
    {
    }

    #[Override]
    public function chosenBy(string $userId): ?Locale
    {
        $language = $this->connection->fetchOne(
            'SELECT language FROM iam_user_preferences WHERE user_id = :userId',
            ['userId' => $userId],
        );

        return \is_string($language) ? Locale::tryFrom($language) : null;
    }
}
