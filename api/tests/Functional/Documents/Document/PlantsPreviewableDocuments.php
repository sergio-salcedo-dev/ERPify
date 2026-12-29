<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Documents\Document;

use Erpify\Documents\Document\Application\Derivative\DocumentDerivativeOrigin;
use Erpify\Documents\Document\Application\Preview\PreviewDocument;
use Erpify\Shared\Images\Application\DeleteImage;
use Erpify\Shared\Images\Domain\ImageId;
use Erpify\Tests\Double\Renderer\FakePageRenderer;
use Erpify\Tests\Support\Database\OwnerConnection;
use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/**
 * `Ready` documents whose original is really sealed, and the bookkeeping a preview test needs around them: the
 * derivative rows a view leaves, the image objects behind them, and the preview's audit rows. Every image a test
 * creates is deleted through the module's own `DeleteImage`, row and bytes.
 *
 * @phpstan-require-extends \Symfony\Bundle\FrameworkBundle\Test\KernelTestCase
 */
trait PlantsPreviewableDocuments
{
    use PlantsScannableDocuments;

    /** @var list<string> */
    private array $imageIdsBefore = [];

    private function beginPreviewCase(): void
    {
        FakePageRenderer::reset();
        $this->emptyDocumentTables();
        $this->deletePreviewRows();
        $this->imageIdsBefore = $this->imageIds();
    }

    private function endPreviewCase(): void
    {
        FakePageRenderer::reset();

        foreach (\array_diff($this->imageIds(), $this->imageIdsBefore) as $created) {
            $this->service(DeleteImage::class)->delete(ImageId::fromString($created));
        }

        $this->discardScannableObjects();
        $this->deletePreviewRows();
        $this->emptyDocumentTables();
    }

    /** What the fake renderer accepts as a PDF: the signature, then anything. */
    private function pdf(int $bytes = 20_000): string
    {
        return "%PDF-1.7\n" . \random_bytes(\max(1, $bytes));
    }

    private function fileReadyDocument(string $plaintext): string
    {
        $id = $this->fileScannableDocument($plaintext);
        $this->connection()->executeStatement(
            "UPDATE document SET state = 'ready' WHERE id = CAST(:id AS UUID)",
            ['id' => $id],
        );

        return $id;
    }

    /**
     * @return list<array{id: string, part: int|null}>
     */
    private function derivativesOf(string $documentId): array
    {
        $rows = [];
        $found = $this->connection()->fetchAllAssociative(
            'SELECT id, origin_part FROM image WHERE origin_type = :type AND origin_id = CAST(:id AS UUID) '
            . 'ORDER BY origin_part',
            ['type' => DocumentDerivativeOrigin::TYPE, 'id' => $documentId],
        );

        foreach ($found as $row) {
            $rows[] = [
                'id' => $this->stringOf($row['id'] ?? null),
                'part' => null === ($row['origin_part'] ?? null) ? null : $this->intOf($row['origin_part']),
            ];
        }

        return $rows;
    }

    /**
     * @return list<string>
     */
    private function imageIds(): array
    {
        $ids = [];

        foreach ($this->connection()->fetchFirstColumn('SELECT id FROM image ORDER BY id') as $id) {
            if (\is_string($id)) {
                $ids[] = $id;
            }
        }

        return $ids;
    }

    /**
     * Every object under the image storage root, so a case proves that bytes nobody kept did not stay behind.
     *
     * @return list<string>
     */
    private function storedImageObjects(): array
    {
        $root = self::getContainer()->getParameter('erpify.images.storage_root');
        $this->assertIsString($root);

        if (!\is_dir($root)) {
            return [];
        }

        $objects = [];
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));

        foreach ($files as $file) {
            if ($file instanceof SplFileInfo && $file->isFile()) {
                $objects[] = $file->getPathname();
            }
        }

        \sort($objects);

        return $objects;
    }

    private function previewRows(?string $documentId = null): int
    {
        return $this->intOf(OwnerConnection::beside($this->connection())->fetchOne(
            'SELECT COUNT(*) FROM audit_log WHERE action = :action'
            . (null === $documentId ? '' : ' AND resource_id = CAST(:id AS UUID)'),
            ['action' => PreviewDocument::AUDIT_ACTION] + (null === $documentId ? [] : ['id' => $documentId]),
        ));
    }

    private function deletePreviewRows(): void
    {
        OwnerConnection::beside($this->connection())->executeStatement(
            'DELETE FROM audit_log WHERE action IN (:preview, :generic)',
            ['preview' => PreviewDocument::AUDIT_ACTION, 'generic' => 'ROUTE_DOCUMENTS_PREVIEW'],
        );
    }
}
