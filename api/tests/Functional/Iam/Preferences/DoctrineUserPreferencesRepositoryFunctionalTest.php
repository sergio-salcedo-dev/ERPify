<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Iam\Preferences;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\DriverException;
use Doctrine\ORM\EntityManagerInterface;
use Erpify\Iam\Preferences\Application\UpdateUserPreferences;
use Erpify\Iam\Preferences\Domain\Entity\UserPreferences;
use Erpify\Iam\Preferences\Domain\Enum\Theme;
use Erpify\Iam\Preferences\Domain\Repository\UserPreferencesRepository;
use Erpify\Iam\Preferences\Infrastructure\Persistence\Doctrine\DoctrineUserPreferencesRepository;
use Erpify\Shared\Uuid\Domain\Uuid;
use Erpify\Tests\Functional\ResolvesContainerServices;
use Override;
use PHPUnit\Framework\Attributes\CoversClass;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The one statement that stores a person's preferences, against REAL Postgres, where its claims are decided:
 * two first writers end in one row with the identity of the first, the stamp moves only with a change and
 * never backwards, nothing is left for the ORM to write again, and the table refuses a theme outside the set.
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
        $update->update($subject, Theme::DARK);
        $first = $this->onlyRow($this->rowsOf($subject));

        // What a second writer that read "no row" before the first one committed does next: it saves an
        // aggregate carrying an id of its own for a person who by now has a row.
        $this->service(EntityManagerInterface::class)->clear();
        $late = UserPreferences::defaultsFor(Uuid::generate(), $subject);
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
        $update->update($subject, Theme::DARK);
        $update->update($subject, Theme::LIGHT);

        $unitOfWork = $this->service(EntityManagerInterface::class)->getUnitOfWork();
        $unitOfWork->computeChangeSets();

        $this->assertSame([], $unitOfWork->getScheduledEntityUpdates());
        $this->assertSame([], $unitOfWork->getScheduledEntityInsertions());
    }

    public function testAWriteCarryingAnOlderStampCannotMoveTheRowBackInTime(): void
    {
        $subject = Uuid::generate();
        $update = $this->service(UpdateUserPreferences::class);
        $update->update($subject, Theme::DARK);
        $this->travel('PT1H');
        $update->update($subject, Theme::LIGHT);
        $stamped = $this->onlyRow($this->rowsOf($subject))['updated_at'];

        // A writer whose clock is behind (another node, or a request that started earlier).
        $this->returnToTheSuiteInstant();
        $update->update($subject, Theme::SYSTEM);

        $row = $this->onlyRow($this->rowsOf($subject));
        $this->assertSame('system', $row['theme']);
        $this->assertSame($stamped, $row['updated_at']);
    }

    public function testTheTableRefusesAThemeOutsideTheSetAndAdmitsEveryThemeOfTheDomain(): void
    {
        $insert = 'INSERT INTO iam_user_preferences (id, user_id, theme, created_at, updated_at) '
            . 'VALUES (:id, :user, :theme, NOW(), NOW())';

        foreach (Theme::values() as $theme) {
            $this->connection->executeStatement(
                $insert,
                ['id' => Uuid::generate(), 'user' => Uuid::generate(), 'theme' => $theme],
            );
        }

        try {
            $this->connection->executeStatement(
                $insert,
                ['id' => Uuid::generate(), 'user' => Uuid::generate(), 'theme' => 'sepia'],
            );
            $this->fail('a theme outside the set must be refused by the table itself');
        } catch (DriverException $refused) {
            $this->assertSame('23514', $refused->getSQLState(), 'a check violation, not some other failure');
        }
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function rowsOf(string $userId): array
    {
        return $this->connection->fetchAllAssociative(
            'SELECT id, theme, created_at, updated_at FROM iam_user_preferences WHERE user_id = CAST(:id AS UUID)',
            ['id' => $userId],
        );
    }
}
