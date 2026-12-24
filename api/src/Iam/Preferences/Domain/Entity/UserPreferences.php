<?php

declare(strict_types=1);

namespace Erpify\Iam\Preferences\Domain\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Erpify\Iam\Preferences\Domain\Enum\Theme;
use Erpify\Shared\Clock\Domain\SystemClock;
use Erpify\Shared\Kernel\Domain\Aggregate\AggregateRoot;
use Erpify\Shared\Privacy\Domain\PersonSubjectReference;
use Erpify\Shared\Uuid\Domain\Uuid;

/**
 * What one person chose about how the application presents itself to them. At most one row per person, and
 * none until they choose something: a person without a row has every preference at its default, which is why
 * {@see self::defaultsFor()} is the only way to build one.
 *
 * The person is held by id. The aggregate that owns credentials and lifecycle lives in another module, and a
 * preference has no business keeping it in memory.
 */
#[ORM\Entity]
#[ORM\Table(name: 'iam_user_preferences')]
#[ORM\UniqueConstraint(name: self::USER_UNIQUE_CONSTRAINT, columns: ['user_id'])]
final class UserPreferences extends AggregateRoot
{
    public const string USER_UNIQUE_CONSTRAINT = 'uniq_iam_user_preferences_user_id';

    #[ORM\Column(name: 'user_id', type: Types::GUID)]
    #[PersonSubjectReference(erasedBy: 'src/Iam/Preferences/Application/PurgeUserPreferences.php')]
    private string $userId;

    #[ORM\Column(length: 16, enumType: Theme::class)]
    private Theme $theme;

    private function __construct(string $id, string $userId, Theme $theme)
    {
        parent::__construct();

        Uuid::ensure($id);
        Uuid::ensure($userId);

        $this->id = $id;
        $this->userId = \strtolower($userId);
        $this->theme = $theme;
    }

    public static function defaultsFor(string $id, string $userId): self
    {
        return new self($id, $userId, Theme::default());
    }

    /**
     * Choosing the theme already held changes nothing, so repeating a write leaves the row as it was.
     */
    public function chooseTheme(Theme $theme): void
    {
        if ($this->theme === $theme) {
            return;
        }

        $this->theme = $theme;
        $this->updatedAt = SystemClock::now();
    }

    public function theme(): Theme
    {
        return $this->theme;
    }

    public function userId(): string
    {
        return $this->userId;
    }
}
