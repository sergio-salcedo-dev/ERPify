<?php

declare(strict_types=1);

namespace Erpify\Iam\Preferences\Domain\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Erpify\Iam\Preferences\Domain\Enum\Language;
use Erpify\Iam\Preferences\Domain\Enum\Theme;
use Erpify\Shared\Clock\Domain\SystemClock;
use Erpify\Shared\Kernel\Domain\Aggregate\AggregateRoot;
use Erpify\Shared\Privacy\Domain\PersonSubjectReference;
use Erpify\Shared\Uuid\Domain\Uuid;

/**
 * What one person chose about how the application presents itself to them. At most one row per person, and
 * none until they choose something. A preference they never chose is `null` rather than a default: whoever
 * reads it decides from the person's device instead, and a stored default would be taken for a choice.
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

    #[ORM\Column(length: 16, nullable: true, enumType: Theme::class)]
    private ?Theme $theme = null;

    #[ORM\Column(length: 2, nullable: true, enumType: Language::class)]
    private ?Language $language = null;

    private function __construct(string $id, string $userId)
    {
        parent::__construct();

        Uuid::ensure($id);
        Uuid::ensure($userId);

        $this->id = $id;
        $this->userId = \strtolower($userId);
    }

    /**
     * A person who has chosen nothing yet.
     */
    public static function undecided(string $id, string $userId): self
    {
        return new self($id, $userId);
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

    /**
     * Choosing the language already held changes nothing, as for {@see self::chooseTheme()}.
     */
    public function chooseLanguage(Language $language): void
    {
        if ($this->language === $language) {
            return;
        }

        $this->language = $language;
        $this->updatedAt = SystemClock::now();
    }

    /**
     * Whether no preference was chosen: such a set says nothing about the person, so it is never stored.
     */
    public function isUndecided(): bool
    {
        return !$this->theme instanceof Theme && !$this->language instanceof Language;
    }

    public function theme(): ?Theme
    {
        return $this->theme;
    }

    public function language(): ?Language
    {
        return $this->language;
    }

    public function userId(): string
    {
        return $this->userId;
    }
}
