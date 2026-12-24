<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Iam\Preferences;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Erpify\Iam\Preferences\Application\PurgeUserPreferences;
use Erpify\Iam\Preferences\Application\UpdateUserPreferences;
use Erpify\Iam\Preferences\Domain\Entity\UserPreferences;
use Erpify\Iam\Preferences\Domain\Enum\Theme;
use Erpify\Iam\Preferences\Domain\Repository\UserPreferencesRepository;
use Erpify\Iam\Preferences\Infrastructure\Persistence\Doctrine\DbalUserPreferencesPersonReferences;
use Erpify\Iam\Preferences\Infrastructure\Persistence\Doctrine\DoctrineUserPreferencesRepository;
use Erpify\Shared\Privacy\Application\ChainedPersonReferenceErasure;
use Erpify\Shared\Privacy\Application\PersonReferenceErasure;
use Erpify\Shared\Uuid\Domain\Uuid;
use Erpify\Tests\Functional\ResolvesContainerServices;
use Override;
use PHPUnit\Framework\Attributes\CoversClass;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The erasure of a person reaches their preferences row through the seam the container hands the identity
 * erasure, and the detective source stops listing them once it has. Asked of the WIRED service, because a
 * use case that is correct and collected by nothing would pass every test of its own.
 *
 * @internal
 */
#[CoversClass(PurgeUserPreferences::class)]
#[CoversClass(ChainedPersonReferenceErasure::class)]
#[CoversClass(DbalUserPreferencesPersonReferences::class)]
#[CoversClass(DoctrineUserPreferencesRepository::class)]
final class UserPreferencesErasureFunctionalTest extends KernelTestCase
{
    use ResolvesContainerServices;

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

    #[Override]
    protected function tearDown(): void
    {
        $this->connection->rollBack();
        parent::tearDown();
    }

    public function testTheWiredErasureDeletesTheSubjectsRowAndLeavesTheOthers(): void
    {
        $subject = Uuid::generate();
        $bystander = Uuid::generate();
        $update = $this->service(UpdateUserPreferences::class);
        $update->update($subject, Theme::DARK);
        $update->update($bystander, Theme::LIGHT);

        $erasure = $this->service(PersonReferenceErasure::class);
        $this->assertInstanceOf(ChainedPersonReferenceErasure::class, $erasure);

        $this->assertSame(1, $erasure->eraseReferencesTo($subject));
        $this->assertSame([$bystander], $this->storedUserIds([$subject, $bystander]));
        $this->assertSame(0, $erasure->eraseReferencesTo($subject), 'a second pass finds nothing');
    }

    public function testTheDetectiveSourceListsAPersonUntilTheirRowIsErased(): void
    {
        $subject = Uuid::generate();
        $this->service(UpdateUserPreferences::class)->update($subject, Theme::DARK);
        $source = new DbalUserPreferencesPersonReferences($this->connection);

        $this->assertContains($subject, $source->retainedPersonIds());

        $this->service(PersonReferenceErasure::class)->eraseReferencesTo($subject);

        $this->assertNotContains($subject, $source->retainedPersonIds());
    }

    public function testTwoFirstWritesOfOnePersonEndInOneRow(): void
    {
        $subject = Uuid::generate();
        $update = $this->service(UpdateUserPreferences::class);
        $update->update($subject, Theme::DARK);

        // What a second writer that read "no row" before the first one committed does next: it saves an
        // aggregate carrying an id of its own for a person who by now has a row.
        self::getContainer()->get(EntityManagerInterface::class)->clear();
        $late = UserPreferences::defaultsFor(Uuid::generate(), $subject);
        $late->chooseTheme(Theme::LIGHT);
        $this->service(UserPreferencesRepository::class)->save($late);

        $themes = $this->connection->fetchFirstColumn(
            'SELECT theme FROM iam_user_preferences WHERE user_id = CAST(:id AS UUID)',
            ['id' => $subject],
        );
        $this->assertSame(['light'], $themes);
    }

    /**
     * @param list<string> $among
     *
     * @return list<string>
     */
    private function storedUserIds(array $among): array
    {
        $stored = $this->connection->fetchFirstColumn('SELECT user_id FROM iam_user_preferences');

        return \array_values(\array_filter($among, static fn (string $id): bool => \in_array($id, $stored, true)));
    }
}
