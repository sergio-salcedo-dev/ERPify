<?php

declare(strict_types=1);

namespace Erpify\Iam\Preferences\Infrastructure\Http;

use Erpify\Iam\Preferences\Domain\Enum\Language;
use Erpify\Iam\Preferences\Domain\Enum\Theme;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

/**
 * The preferences a person submits: at least one of them. One that is left out keeps its stored value, so a
 * client that knows of one preference, or holds an old copy of another, cannot undo what it did not mean to
 * touch.
 */
final readonly class UpdateMyPreferencesRequest
{
    /**
     * Stands for a member the body left out. The byte is not valid UTF-8, so no JSON document can carry it:
     * `null` and the empty string stay values a request spelled, and both are refused.
     */
    private const string ABSENT = "\xFF";

    public function __construct(
        #[Assert\Choice(callback: [self::class, 'themes'])]
        public string $theme = self::ABSENT,
        #[Assert\Choice(callback: [self::class, 'languages'])]
        public string $language = self::ABSENT,
    ) {
    }

    #[Assert\Callback]
    public function requireAChoice(ExecutionContextInterface $context): void
    {
        if (self::ABSENT !== $this->theme || self::ABSENT !== $this->language) {
            return;
        }

        $context->buildViolation('Choose at least one preference.')->addViolation();
    }

    public function theme(): ?Theme
    {
        return self::ABSENT === $this->theme ? null : Theme::from($this->theme);
    }

    public function language(): ?Language
    {
        return self::ABSENT === $this->language ? null : Language::from($this->language);
    }

    /**
     * @return list<string>
     */
    public static function themes(): array
    {
        return [...Theme::values(), self::ABSENT];
    }

    /**
     * @return list<string>
     */
    public static function languages(): array
    {
        return [...Language::values(), self::ABSENT];
    }
}
