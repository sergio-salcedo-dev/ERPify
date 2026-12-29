<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Gate\TenantIsolation;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Erpify\Backoffice\BankAccount\Domain\Enum\EvidenceKind;
use Erpify\Documents\Document\Application\ReceiveDocument;
use Erpify\Documents\Document\Application\Upload\CommitUpload;
use Erpify\Documents\Document\Application\Upload\IdempotencyKeyHasher;
use Erpify\Documents\Document\Application\Upload\UploadEvidence;
use Erpify\Documents\Document\Domain\DocumentState;
use Erpify\Documents\Document\Domain\Entity\Document;
use Erpify\Documents\Document\Domain\Entity\UploadIntent;
use Erpify\Documents\Document\Domain\IntakeMetadata;
use Erpify\Documents\Document\Domain\OriginalContent;
use Erpify\Documents\Document\Domain\Repository\DocumentRepository;
use Erpify\Documents\Document\Domain\Repository\UploadIntentRepository;
use Erpify\Documents\Document\Domain\Storage\DocumentStorage;
use Erpify\Documents\Document\Domain\Upload\LegalBasis;
use Erpify\Documents\Document\Domain\Upload\RetentionReason;
use Erpify\Shared\Crypto\Application\EnvelopeEncryptor;
use Erpify\Shared\Crypto\Application\StreamEnvelopeEncryptor;
use Erpify\Shared\Crypto\Domain\EncryptionScopeId;
use Erpify\Shared\Persistence\Application\TransactionManager;
use Erpify\Shared\Tenancy\Application\TenantContext;
use Erpify\Shared\Uuid\Domain\Uuid;
use Psr\Container\ContainerInterface;
use RuntimeException;
use Symfony\Component\Uid\Uuid as RandomUuid;

/**
 * The documents and declared uploads of one organization. SQL writes only what no factory can: the state a document
 * reaches through the scanner.
 *
 * @internal
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects") a stored document is a sealed object, its key, its row and its log
 */
final readonly class SeededDocuments
{
    private const string PDF = "%PDF-1.7\n";

    public function __construct(private ContainerInterface $container)
    {
    }

    /**
     * Documents in the states a route treats apart, sent by somebody other than whoever asks for them, and two uploads
     * the administrator declared and nobody has sent yet: a first version and the next one of a document.
     *
     * @return array<string, string>
     */
    public function of(string $administrator, string $uploader, string $token): array
    {
        $document = $this->document($uploader, 'contract-' . $token, DocumentState::Ready);
        $evidence = $this->document($uploader, 'evidence-' . $token, DocumentState::Ready);
        $renewed = $this->document($uploader, 'renewed-' . $token, DocumentState::Ready, $evidence);
        $failed = $this->document($uploader, 'failed-' . $token, DocumentState::ScanFailed);

        return [
            'document' => $document->documentId(),
            'readyDocumentScope' => $document->scopeId(),
            'evidenceDocumentScope' => $evidence->scopeId(),
            'renewedDocument' => $renewed->documentId(),
            'renewedDocumentScope' => $renewed->scopeId(),
            'failedDocument' => $failed->documentId(),
            'failedDocumentScope' => $failed->scopeId(),
            'filename' => 'contract-' . $token,
            'series' => $document->seriesId(),
            'evidenceSeries' => $evidence->seriesId(),
            ...$this->declaration($administrator, 'upload', 'idempotencyKey', 'first-' . $token),
            ...$this->declaration(
                $administrator,
                'versionUpload',
                'versionKey',
                'next-' . $token,
                $document->documentId(),
            ),
            'evidenceDocument' => $evidence->documentId(),
        ];
    }

    /**
     * @return array<string, string>
     */
    private function declaration(
        string $actorId,
        string $upload,
        string $key,
        string $value,
        ?string $predecessorId = null,
    ): array {
        $id = Uuid::generate();
        $scope = RandomUuid::v4()->toRfc4122();
        $hash = $this->service(IdempotencyKeyHasher::class)->hash($actorId, $value);
        $intents = $this->service(UploadIntentRepository::class);
        $intents->insertUnlessKeyTaken(UploadIntent::declare(
            $id,
            $this->service(TenantContext::class)->organizationId(),
            $actorId,
            $scope,
            \strlen(TenantRouteRequests::UPLOADED),
            \hash('sha256', TenantRouteRequests::UPLOADED),
            $hash,
            RetentionReason::ContractExecution,
            LegalBasis::LegitimateInterests,
            null,
            $intents->now(),
            $predecessorId,
        ));

        return [$upload => $id, $upload . 'DocumentScope' => $scope, $key => $value, $key . 'Hash' => $hash];
    }

    private function document(
        string $uploaderId,
        string $filename,
        DocumentState $state,
        ?Document $predecessor = null,
    ): Document {
        $scope = RandomUuid::v4()->toRfc4122();
        $encryptionScope = EncryptionScopeId::forDocument($scope);
        $plaintext = self::PDF . $filename;
        $storage = $this->service(DocumentStorage::class);
        $sealer = $this->service(StreamEnvelopeEncryptor::class);

        $source = \fopen('php://memory', 'w+') ?: throw new RuntimeException('No memory stream.');
        \fwrite($source, $plaintext);
        \rewind($source);
        $storage->stageWith($scope, static function ($sink) use ($sealer, $encryptionScope, $source): void {
            $sealer->seal($encryptionScope, $source, $sink, UploadEvidence::ORIGINAL_ASSOCIATED_DATA);
        });
        \fclose($source);

        $intake = new IntakeMetadata(
            $this->service(EnvelopeEncryptor::class)->encrypt(
                $encryptionScope,
                $filename . '.pdf',
                CommitUpload::filenameAssociatedData($scope),
            ),
            EvidenceKind::OwnershipCertificate->retentionReason(),
            EvidenceKind::OwnershipCertificate->legalBasis(),
        );
        $document = $this->service(TransactionManager::class)->transactional(
            fn (): Document => $this->service(ReceiveDocument::class)->receiveWithin(
                $scope,
                $uploaderId,
                new OriginalContent(\hash('sha256', $plaintext), \strlen($plaintext)),
                intake: $intake,
                predecessor: $predecessor,
            ),
        );
        $storage->promote($scope);
        $this->service(DocumentRepository::class)->markPromoted(
            $this->service(TenantContext::class)->organizationId(),
            $document->documentId(),
        );
        $this->service(Connection::class)->executeStatement(
            'UPDATE document SET state = :state WHERE id = CAST(:id AS uuid)',
            ['state' => $state->value, 'id' => $document->documentId()],
        );
        $this->service(EntityManagerInterface::class)->refresh($document);

        return $document;
    }

    /**
     * @template T of object
     *
     * @param class-string<T> $id
     *
     * @return T
     */
    private function service(string $id): object
    {
        $service = $this->container->get($id);

        return $service instanceof $id ? $service : throw new RuntimeException($id . ' is not a service.');
    }
}
