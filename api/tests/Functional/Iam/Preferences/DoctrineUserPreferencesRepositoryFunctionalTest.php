<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Iam\Preferences;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\DriverException;
use Doctrine\ORM\EntityManagerInterface;
use Erpify\Iam\Preferences\Application\UpdateUserPreferences;
use Erpify\Iam\Preferences\Domain\Entity\UserPreferences;
use Erpify\Iam\Preferences\Domain\Enum\Language;
use Erpify\Iam\Preferences\Domain\Enum\Theme;
use Erpify\Iam\Preferences\Domain\Repository\UserPreferencesRepository;
use Erpify\Iam\Preferences\Infrastructure\Persistence\Doctrine\DoctrineUserPreferencesRepository;
use Erpify\Shared\Uuid\Domain\Uuid;
use Erpify\Tests\Functional\ResolvesContainerServices;
use Override;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The one statement that stores a person's preferences, against REAL Postgres, where its claims are decided:
 * two first writers end in one row with the identity of the first, the stamp moves only with a change and
 * never backwards, one preference never erases the other, nothing is left for the ORM to write again, and the
 * table refuses a value outside each set.
 *
 * Each test runs inside a rolled-back transaction.
 *
 * @internal
 */
#[CoversClass(DoctrineUserPreferencesRepository::class)]
final class DoctrineUserPreferencesRepositoryFunctionalTest extends KernelTestCase
{
    use ReadsPreferenceRows;
    use ResolvesContainerServices;
    use TravelsThroughTime;

    private Connection $connection;

    #[Override]
    protected function setUp(): void
    {
        self::bootKernel();

        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $this->assertInstanceOf(EntityManagerInterface::class, $entityManager);
        $this->connection = $entityManager->getConnection();
        $this->connection->beginTransaction();
    }

    protected function tearDown(): void
    {
        $this->connection->rollBack();
        $this->returnToTheSuiteInstant();
        parent::tearDown();
    }

    public function testTwoFirstWritesOfOnePersonEndInOneRow(): void
    {
        $subject = Uuid::generate();
        $update = $this->service(UpdateUserPreferences::class);
        $update->update($subject, Theme::DARK, null);
        $first = $this->onlyRow($this->rowsOf($subject));

        // What a second writer that read "no row" before the first one committed does next: it saves an
        // aggregate carrying an id of its own for a person who by now has a row.
        $this->service(EntityManagerInterface::class)->clear();
        $late = UserPreferences::undecided(Uuid::generate(), $subject);
        $late->chooseTheme(Theme::LIGHT);
        $this->service(UserPreferencesRepository::class)->save($late);

        $after = $this->onlyRow($this->rowsOf($subject));
        $this->assertSame('light', $after['theme']);
        $this->assertSame($first['id'], $after['id'], 'the row keeps the identity of its first insert');
        $this->assertSame($first['created_at'], $after['created_at']);
    }

    public function testAnUpdateLeavesNothingForALaterFlushToWriteAgain(): void
    {
        $subject = Uuid::generate();
        $update = $this->service(UpdateUserPreferences::class);
        $update->update($subject, Theme::DARK, null);
        $update->update($subject, Theme::LIGHT, null);

        $unitOfWork = $this->service(EntityManagerInterface::class)->getUnitOfWork();
        $unitOfWork->computeChangeSets();

        $this->assertSame([], $unitOfWork->getScheduledEntityUpdates());
        $this->assertSame([], $unitOfWork->getScheduledEntityInsertions());
    }

    public function testAWriteCarryingAnOlderStampCannotMoveTheRowBackInTime(): void
    {
        $subject = Uuid::generate();
        $update = $this->service(UpdateUserPreferences::class);
        $update->update($subject, Theme::DARK, null);
        $this->travel('PT1H');
        $update->update($subject, Theme::LIGHT, null);
        $stamped = $this->onlyRow($this->rowsOf($subject))['updated_at'];

        // A writer whose clock is behind (another node, or a request that started earlier).
        $this->returnToTheSuiteInstant();
        $update->update($subject, Theme::SYSTEM, null);

        $row = $this->onlyRow($this->rowsOf($subject));
        $this->assertSame('system', $row['theme']);
        $this->assertSame($stamped, $row['updated_at']);
    }

    /**
     * What a second device does: it writes one preference knowing nothing of the other, which has meanwhile
     * been chosen elsewhere. Neither order may lose either choice.
     */
    #[DataProvider('provideAWriterThatNeverSawTheOtherPreferenceKeepsItCases')]
    public function testAWriterThatNeverSawTheOtherPreferenceKeepsIt(bool $themeFirst): void
    {
        $subject = Uuid::generate();
        $theme = UserPreferences::undecided(Uuid::generate(), $subject);
        $theme->chooseTheme(Theme::DARK);
        $language = UserPreferences::undecided(Uuid::generate(), $subject);
        $language->chooseLanguage(Language::SPANISH);

        $repository = $this->service(UserPreferencesRepository::class);
        $repository->save($themeFirst ? $theme : $language);
        $answered = $repository->save($themeFirst ? $language : $theme);

        $row = $this->onlyRow($this->rowsOf($subject));
        $this->assertSame('dark', $row['theme']);
        $this->assertSame('es', $row['language']);
        $this->assertSame(Theme::DARK, $answered->theme(), 'the answer is what the row holds, not what was sent');
        $this->assertSame(Language::SPANISH, $answered->language());
    }

    /**
     * @return iterable<string, array{bool}>
     */
    public static function provideAWriterThatNeverSawTheOtherPreferenceKeepsItCases(): iterable
    {
        yield 'the theme is stored first' => [true];
        yield 'the language is stored first' => [false];
    }

    public function testTheAnswerIsTheRowEvenWhenTheRequestAlreadyHeldAnOlderCopyOfIt(): void
    {
        $subject = Uuid::generate();
        $repository = $this->service(UserPreferencesRepository::class);
        $this->service(UpdateUserPreferences::class)->update($subject, Theme::DARK, null);
        $this->assertInstanceOf(UserPreferences::class, $repository->findByUserId($subject));
        $this->connection->executeStatement(
            "UPDATE iam_user_preferences SET language = 'en' WHERE user_id = CAST(:id AS UUID)",
            ['id' => $subject],
        );

        $answered = $this->service(UpdateUserPreferences::class)->update($subject, Theme::LIGHT, null);

        $this->assertSame(Theme::LIGHT, $answered->theme());
        $this->assertSame(Language::ENGLISH, $answered->language());
    }

    /**
     * @param list<string> $admitted
     */
    #[DataProvider('provideTheTableRefusesAValueOutsideTheSetAndAdmitsEveryOneOfTheDomainCases')]
    public function testTheTableRefusesAValueOutsideTheSetAndAdmitsEveryOneOfTheDomain(
        string $column,
        array $admitted,
        string $refused,
    ): void {
        $insert = \sprintf(
            'INSERT INTO iam_user_preferences (id, user_id, %s, created_at, updated_at) '
            . 'VALUES (:id, :user, :value, NOW(), NOW())',
            $column,
        );

        foreach ([...$admitted, null] as $value) {
            $this->connection->executeStatement(
                $insert,
                ['id' => Uuid::generate(), 'user' => Uuid::generate(), 'value' => $value],
            );
        }

        try {
            $this->connection->executeStatement(
                $insert,
                ['id' => Uuid::generate(), 'user' => Uuid::generate(), 'value' => $refused],
            );
            $this->fail('a value outside the set must be refused by the table itself');
        } catch (DriverException $driverException) {
            $this->assertSame('23514', $driverException->getSQLState(), 'a check violation, not some other failure');
        }
    }

    /**
     * @return iterable<string, array{string, list<string>, string}>
     */
    public static function provideTheTableRefusesAValueOutsideTheSetAndAdmitsEveryOneOfTheDomainCases(): iterable
    {
        yield 'theme' => ['theme', Theme::values(), 'sepia'];
        yield 'language' => ['language', Language::values(), 'fr'];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function rowsOf(string $userId): array
    {
        return $this->connection->fetchAllAssociative(
            'SELECT id, theme, language, created_at, updated_at FROM iam_user_preferences'
            . ' WHERE user_id = CAST(:id AS UUID)',
            ['id' => $userId],
        );
    }
}
