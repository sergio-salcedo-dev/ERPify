<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Documents\Document;

use Doctrine\DBAL\Exception\DriverException;
use Erpify\Documents\Document\Domain\DocumentState;
use Erpify\Documents\Document\Domain\Upload\UploadIntentState;
use Erpify\Shared\Tenancy\Infrastructure\ScopedTenantContext;
use Erpify\Shared\Uuid\Domain\Uuid;
use Erpify\Tests\Functional\ResolvesContainerServices;
use Erpify\Tests\Functional\SeatsAnOrganization;
use Override;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The database's answer about a document to a process that says for whom it asks: nobody. A staging or preview sweep
 * that asks this way, and knows nothing of organizations, deletes what it is told has no row, so for a row that is
 * there the answer has to be an error. The statements are the ones such a sweep sends, with no organization in them.
 *
 * @internal
 */
#[CoversNothing]
final class DocumentRowsRefuseNobodyFunctionalTest extends KernelTestCase
{
    use PlantsDocumentRows;
    use PlantsUploadIntents;
    use ResolvesContainerServices;
    use SeatsAnOrganization;

    #[Override]
    protected function setUp(): void
    {
        self::bootKernel();
        $this->emptyDocumentTables();
        $this->service(ScopedTenantContext::class)->enter(null);
    }

    #[Test]
    #[DataProvider('provideARowThatIsThereIsAnErrorAndNotAnAbsenceCases')]
    public function aRowThatIsThereIsAnErrorAndNotAnAbsence(string $statement, string $column): void
    {
        $document = $this->plantDocument(Uuid::generate(), DocumentState::Ready);
        $this->plantCustody($document, 1, Uuid::generate());
        $intent = $this->plantIntent(Uuid::generate(), UploadIntentState::Declared, claimed: false);
        $value = match ($column) {
            'document' => $document,
            'scope' => $this->stringOf($this->connection()->fetchOne('SELECT scope_id FROM document')),
            default => $intent->scopeId,
        };

        // The owner finds the row with the same statement, so what follows is a refusal and not a miss.
        $this->assertNotFalse($this->connection()->fetchOne($statement, [$value]));

        try {
            $this->application()->fetchOne($statement, [$value]);
            $this->fail('nobody was told the row is absent');
        } catch (DriverException $driverException) {
            $this->assertSame('42501', $driverException->getSQLState());
            $this->assertStringContainsString('acts for no organization', $driverException->getMessage());
        }
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function provideARowThatIsThereIsAnErrorAndNotAnAbsenceCases(): iterable
    {
        yield 'the document of a staged object' => ['SELECT 1 FROM document WHERE scope_id = ?', 'scope'];
        yield 'the intent of a staged object' => ['SELECT 1 FROM upload_intent WHERE scope_id = ?', 'intent'];
        yield 'the document of a preview' => ['SELECT state FROM document WHERE id = ?', 'document'];
        yield 'a series' => ['SELECT 1 FROM document_series WHERE id = ?', 'document'];
        yield 'a custody trail' => ['SELECT seq FROM document_custody WHERE document_id = ?', 'document'];
    }
}
