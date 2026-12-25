<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Iam\Preferences;

use Doctrine\ORM\EntityManagerInterface;
use Erpify\Iam\Preferences\Application\UpdateUserPreferences;
use Erpify\Iam\Preferences\Domain\Enum\Theme;
use Erpify\Iam\Preferences\Infrastructure\Persistence\Doctrine\DbalRecipientLocale;
use Erpify\Shared\I18n\Application\RecipientLocale;
use Erpify\Shared\I18n\Domain\Locale;
use Erpify\Shared\Uuid\Domain\Uuid;
use Erpify\Tests\Functional\ResolvesContainerServices;
use Override;
use PHPUnit\Framework\Attributes\CoversClass;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The language a mail asks for, read from the row the preferences route writes, against REAL Postgres. Each test
 * runs inside a rolled-back transaction.
 *
 * @internal
 */
#[CoversClass(DbalRecipientLocale::class)]
final class DbalRecipientLocaleTest extends KernelTestCase
{
    use ResolvesContainerServices;

    private RecipientLocale $languages;

    #[Override]
    protected function setUp(): void
    {
        self::bootKernel();
        $this->service(EntityManagerInterface::class)->beginTransaction();
        $this->languages = $this->service(RecipientLocale::class);
    }

    protected function tearDown(): void
    {
        $this->service(EntityManagerInterface::class)->rollback();
        parent::tearDown();
    }

    public function testAPersonWithNoRowOrNoLanguageInItHasChosenNone(): void
    {
        $person = Uuid::generate();
        $this->assertNull($this->languages->chosenBy($person));

        $this->service(UpdateUserPreferences::class)->update($person, Theme::DARK, null);

        $this->assertNull($this->languages->chosenBy($person));
    }

    /** One worker answers for days: a change made meanwhile is what the next mail speaks. */
    public function testEachPersonsLanguageIsReadAsItStandsNow(): void
    {
        $person = Uuid::generate();
        $other = Uuid::generate();
        $preferences = $this->service(UpdateUserPreferences::class);
        $preferences->update($person, null, Locale::ES);
        $preferences->update($other, null, Locale::EN);

        $this->assertSame(Locale::ES, $this->languages->chosenBy($person));
        $this->assertSame(Locale::EN, $this->languages->chosenBy($other));

        // Written by another process: nothing this one holds in memory is told.
        $this->service(EntityManagerInterface::class)->getConnection()->executeStatement(
            "UPDATE iam_user_preferences SET language = 'en' WHERE user_id = :id",
            ['id' => $person],
        );

        $this->assertSame(Locale::EN, $this->languages->chosenBy($person));
    }
}
