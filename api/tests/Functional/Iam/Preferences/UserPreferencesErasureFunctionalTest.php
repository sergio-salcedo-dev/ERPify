<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Iam\Preferences;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Erpify\Iam\Preferences\Application\PurgeUserPreferences;
use Erpify\Iam\Preferences\Application\UpdateUserPreferences;
use Erpify\Iam\Preferences\Domain\Enum\Language;
use Erpify\Iam\Preferences\Domain\Enum\Theme;
use Erpify\Iam\Preferences\Infrastructure\Persistence\Doctrine\DbalUserPreferencesPersonReferences;
use Erpify\Shared\Privacy\Application\ChainedPersonReferenceErasure;
use Erpify\Shared\Privacy\Application\PersonReferenceErasure;
use Erpify\Shared\Uuid\Domain\Uuid;
use Erpify\Tests\Functional\ResolvesContainerServices;
use Erpify\Tests\Support\PHPUnit\FreezeSystemClockExtension;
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

    protected function tearDown(): void
    {
        $this->connection->rollBack();
        FreezeSystemClockExtension::pin();
        parent::tearDown();
    }

    public function testTheWiredErasureDeletesTheSubjectsRowAndLeavesTheOthers(): void
    {
        $subject = Uuid::generate();
        $bystander = Uuid::generate();
        $update = $this->service(UpdateUserPreferences::class);
        $update->update($subject, Theme::DARK, Language::SPANISH);
        $update->update($bystander, Theme::LIGHT, null);

        $erasure = $this->service(PersonReferenceErasure::class);
        $this->assertInstanceOf(ChainedPersonReferenceErasure::class, $erasure);

        $this->assertSame(
            ['documents' => 0, 'preferences' => 1],
            $erasure->eraseReferencesTo($subject)->byHolder(),
            'every wired holder ran and is counted apart',
        );
        $this->assertSame([$bystander], $this->storedUserIds([$subject, $bystander]));
        $this->assertSame(0, $erasure->eraseReferencesTo($subject)->total(), 'a second pass finds nothing');
    }

    public function testARowHoldingALanguageAloneIsErasedToo(): void
    {
        $subject = Uuid::generate();
        $this->service(UpdateUserPreferences::class)->update($subject, null, Language::SPANISH);
        $this->assertSame([$subject], $this->storedUserIds([$subject]));

        $erased = $this->service(PersonReferenceErasure::class)->eraseReferencesTo($subject);

        $this->assertSame(1, $erased->total());
        $this->assertSame([], $this->storedUserIds([$subject]));
    }

    public function testTheDetectiveSourceListsAPersonUntilTheirRowIsErased(): void
    {
        $subject = Uuid::generate();
        $this->service(UpdateUserPreferences::class)->update($subject, Theme::DARK, null);
        $source = new DbalUserPreferencesPersonReferences($this->connection);

        $this->assertContains($subject, $source->retainedPersonIds());

        $this->service(PersonReferenceErasure::class)->eraseReferencesTo($subject);

        $this->assertNotContains($subject, $source->retainedPersonIds());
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
