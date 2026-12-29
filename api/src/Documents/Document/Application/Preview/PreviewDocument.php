<?php

declare(strict_types=1);

namespace Erpify\Documents\Document\Application\Preview;

use Erpify\Documents\Document\Application\Derivative\DocumentDerivativeOrigin;
use Erpify\Documents\Document\Application\Derivative\MaterialiseDocumentDerivative;
use Erpify\Documents\Document\Application\Scanning\WriteCallbackStream;
use Erpify\Documents\Document\Application\Upload\UploadEvidence;
use Erpify\Documents\Document\Domain\DocumentState;
use Erpify\Documents\Document\Domain\Entity\Document;
use Erpify\Documents\Document\Domain\Exception\DocumentGone;
use Erpify\Documents\Document\Domain\Exception\DocumentIntegrityFailure;
use Erpify\Documents\Document\Domain\Exception\DocumentNotFound;
use Erpify\Documents\Document\Domain\Exception\DocumentNotReadable;
use Erpify\Documents\Document\Domain\Exception\InvalidPreviewPage;
use Erpify\Documents\Document\Domain\Exception\PreviewPageNotFound;
use Erpify\Documents\Document\Domain\Exception\PreviewRendererUnavailable;
use Erpify\Documents\Document\Domain\Exception\PreviewUnavailable;
use Erpify\Documents\Document\Domain\Preview\PageRenderer;
use Erpify\Documents\Document\Domain\Preview\PageRendering;
use Erpify\Documents\Document\Domain\Preview\PreviewPolicy;
use Erpify\Documents\Document\Domain\Preview\PreviewRenderLock;
use Erpify\Documents\Document\Domain\Repository\DocumentRepository;
use Erpify\Documents\Document\Domain\Storage\DocumentStorage;
use Erpify\Documents\Document\Domain\Storage\ObjectNotFound;
use Erpify\Shared\Audit\Application\AuditLogger;
use Erpify\Shared\Audit\Domain\AuditLevel;
use Erpify\Shared\Audit\Domain\AuditMetadataKey;
use Erpify\Shared\Audit\Domain\AuditResource;
use Erpify\Shared\Crypto\Application\StreamEnvelopeEncryptor;
use Erpify\Shared\Crypto\Domain\EncryptionScopeId;
use Erpify\Shared\Crypto\Domain\Exception\DecryptionFailed;
use Erpify\Shared\Crypto\Domain\Exception\DekDestroyed;
use Erpify\Shared\Crypto\Domain\Exception\StreamTransferFailed;
use Erpify\Shared\Images\Application\CanonicalImageBytes;
use Erpify\Shared\Images\Domain\DerivativeOrigin;
use Erpify\Shared\Images\Domain\Exception\DerivativeOriginNotLive;
use Erpify\Shared\Images\Domain\Exception\EmptyImageInput;
use Erpify\Shared\Images\Domain\Exception\ImageDecodingFailed;
use Erpify\Shared\Images\Domain\Exception\ImageProcessingException;
use Erpify\Shared\Images\Domain\Exception\UnsupportedImageFormat;
use Erpify\Shared\Persistence\Domain\Exception\ConcurrentUniqueWrite;
use Erpify\Shared\Tenancy\Application\TenantContext;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Answers ONE page of a `Ready` document as an image, for a caller already authorised. The page is rendered on its
 * first view and kept as a dependent derivative of the document (an `image` row carrying the document as origin and
 * the page as its part); every later view reads that derivative and never touches the original.
 *
 * **First view.** Under the document's render lock, and only if the page is still not kept, the original is unsealed
 * once, straight into the renderer: nothing is buffered and no plaintext touches a file here. Nothing leaves the
 * process until the first chunk has been seen to start like a PDF, and the renderer is asked for the page only after
 * the bytes sent matched the row's size and digest, so it never renders an object that is not the original. What it
 * answers goes through the images pipeline like any upload, which re-encodes it: the bytes kept and served are the
 * pipeline's, never the renderer's own.
 *
 * **A wait is short and renders are few.** A view that finds its document being rendered waits two seconds and is
 * then told to come back, and at most two documents are rendered at once: a first view holds a server thread, and
 * the rest of the API answers from the same pool. The row is read again once the page is in hand, so a document
 * erased, or taken out of `Ready`, during a wait or a render is answered as one.
 *
 * **Who wins a race.** The lock orders renders of one document; what keeps a page from being kept twice is the row's
 * unique constraint, and the loser of that insert serves the winner's page. The document's erasure does not take the
 * lock: the derivative is admitted under `FOR SHARE` on the document row, so an erasure that commits first refuses
 * it and one that commits after releases it.
 *
 * **Translation.** As {@see \Erpify\Documents\Document\Application\Read\ReadDocument} translates it, since this is a
 * read of the sealed original: before a crypto outcome is answered the row is re-read, an `Erased` row answers
 * {@see DocumentGone} with no alarm, a destroyed key under any other state answers gone with an alarm, and a missing
 * object, a failed authentication or a size or digest mismatch answers {@see DocumentIntegrityFailure}.
 *
 * **The audit row** (`DOCUMENT_PREVIEW_READ`, level `security`, resource `Document`, the page as metadata) is
 * written once the page is in hand and before it is handed back, so a failed write is a 5xx with no byte served and a
 * refused view writes none. The writer joins whatever transaction is open, so call {@see open()} with none.
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects") the orchestrator of one preview
 * @SuppressWarnings("PHPMD.ExcessiveClassComplexity") one branch per ending of a render, each a different answer
 */
final readonly class PreviewDocument
{
    public const string AUDIT_ACTION = 'DOCUMENT_PREVIEW_READ';

    /** What the renderer answers; the images pipeline detects the type itself and refuses a mismatch. */
    private const string RENDERED_MEDIA_TYPE = 'image/png';

    private const string RESOURCE_TYPE = 'Document';

    public function __construct(
        private DocumentRepository $documents,
        private DocumentStorage $storage,
        private StreamEnvelopeEncryptor $encryptor,
        private PageRenderer $renderer,
        private PreviewRenderLock $renderLock,
        private MaterialiseDocumentDerivative $materialiseDerivative,
        private KeptPages $keptPages,
        private AuditLogger $auditLogger,
        private TenantContext $tenant,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * @throws InvalidPreviewPage         when `$page` is outside 1..{@see PreviewPolicy::MAX_PAGES}
     * @throws DocumentNotFound           when no row exists
     * @throws DocumentGone               when the row is `Erased`, or the key is destroyed under a live-looking row
     * @throws DocumentNotReadable        in every other state but `Ready`
     * @throws PreviewUnavailable         when the document is not a PDF or cannot be rendered
     * @throws PreviewPageNotFound        when the document has fewer pages
     * @throws PreviewRendererUnavailable when the page cannot be rendered now
     * @throws DocumentIntegrityFailure   when the original is missing, fails authentication or does not match the row
     */
    public function open(string $documentId, int $page): DocumentPreview
    {
        if ($page < 1 || $page > PreviewPolicy::MAX_PAGES) {
            throw InvalidPreviewPage::create();
        }

        $document = $this->documents->findById(
            $this->tenant->organizationId(),
            $documentId,
        ) ?? throw DocumentNotFound::create();

        if (DocumentState::Erased === $document->state()) {
            throw DocumentGone::create();
        }

        $document->assertReadable();

        // The row's own id, never the caller's spelling of it: the lookup is case-insensitive, and an upper-cased id
        // would otherwise be audited, locked and logged as a second document.
        $documentId = $document->documentId();
        $origin = DocumentDerivativeOrigin::of($documentId);
        $original = [$document->scopeId(), $document->digest(), $document->sizeBytes()];

        $kept = $this->keptPages->find($origin, $page) ?? $this->renderLock->whileHolding(
            $documentId,
            fn (): CanonicalImageBytes => $this->keptPages->find($origin, $page)
                ?? $this->renderAndKeep($origin, $page, ...$original),
        );

        // The page is in hand, and the first look at the row may be a wait and a render old: it is read again, so a
        // document erased or taken out of `Ready` meanwhile is answered as one, whichever path found its page.
        $this->assertStillReadable($documentId);

        $this->auditLogger->log(
            self::AUDIT_ACTION,
            AuditLevel::SECURITY,
            AuditResource::of(self::RESOURCE_TYPE, $documentId),
            [AuditMetadataKey::Page->value => $page],
        );

        return new DocumentPreview($kept->bytes, $kept->mediaType);
    }

    private function assertStillReadable(string $documentId): void
    {
        $document = $this->documents->findById(
            $this->tenant->organizationId(),
            $documentId,
        ) ?? throw DocumentNotFound::create();

        if (DocumentState::Erased === $document->state()) {
            throw DocumentGone::create();
        }

        $document->assertReadable();
    }

    private function renderAndKeep(
        DerivativeOrigin $origin,
        int $page,
        string $scopeId,
        string $digest,
        int $size,
    ): CanonicalImageBytes {
        $documentId = $origin->id;
        $rendered = $this->render($documentId, $page, $scopeId, $digest, $size);

        try {
            $this->materialiseDerivative->materialise($documentId, $rendered, self::RENDERED_MEDIA_TYPE, $page);
        } catch (ConcurrentUniqueWrite) {
            // Another request kept this page between the look and the insert: its derivative is the page.
        } catch (DerivativeOriginNotLive) {
            throw $this->isErased($documentId) ? DocumentGone::create() : DocumentNotReadable::create();
        } catch (EmptyImageInput|ImageDecodingFailed|UnsupportedImageFormat) {
            throw $this->unavailable($documentId, $page, PreviewUnavailable::REASON_NOT_AN_IMAGE);
        } catch (ImageProcessingException $failure) {
            // The pipeline could not process what is an image: its own fault or its own limit, not the document's.
            $this->logger->error('A rendered document page could not be processed.', [
                'documentId' => $documentId,
                'page' => $page,
                'exceptionClass' => $failure::class,
            ]);

            throw PreviewRendererUnavailable::create();
        }

        return $this->keptPages->find($origin, $page) ?? throw PreviewRendererUnavailable::create();
    }

    /**
     * Unseals the original into the renderer and answers the rendered page.
     */
    private function render(string $documentId, int $page, string $scopeId, string $digest, int $size): string
    {
        $session = new PreviewSession($this->renderer, $page, $size);

        try {
            $this->unsealInto($scopeId, $session->accept(...));

            return $this->renderVerified($documentId, $page, $session, $digest);
        } catch (StreamTransferFailed $cause) {
            throw $this->afterInterruptedTransfer($documentId, $page, $session, $cause);
        } catch (DekDestroyed $cause) {
            throw $this->refusal($documentId, 'key-destroyed', $cause);
        } catch (DecryptionFailed $cause) {
            throw $this->refusal($documentId, 'authentication-failed', $cause);
        } catch (ObjectNotFound $cause) {
            throw $this->refusal($documentId, 'object-missing', $cause);
        } finally {
            $session->abandon();
        }
    }

    private function renderVerified(string $documentId, int $page, PreviewSession $session, string $digest): string
    {
        $rendering = $session->rendering();

        if (!$rendering instanceof PageRendering) {
            // An original with no byte in it: nothing was sent, and nothing can be rendered of it.
            throw $this->unavailable($documentId, $page, PreviewUnavailable::REASON_NOT_A_PDF);
        }

        if (!$session->sizeMatches()) {
            throw $this->refusal($documentId, 'size-mismatch');
        }

        if (!$session->digestMatches($digest)) {
            throw $this->refusal($documentId, 'digest-mismatch');
        }

        try {
            return $rendering->render();
        } catch (PreviewUnavailable $unavailable) {
            throw $this->unavailable($documentId, $page, $unavailable->reason());
        }
    }

    /**
     * Why an unseal that stopped early stopped, as what the caller is answered. The session refused the bytes for a
     * reason of its own in every case but the last, where the transfer itself failed — a storage read that broke
     * or stalled, before the first chunk included — and that failure propagates untranslated, as on the read.
     */
    private function afterInterruptedTransfer(
        string $documentId,
        int $page,
        PreviewSession $session,
        StreamTransferFailed $cause,
    ): Throwable {
        return match (true) {
            $session->overran() => $this->refusal($documentId, 'size-mismatch'),
            $session->notAPdf() => $this->unavailable($documentId, $page, PreviewUnavailable::REASON_NOT_A_PDF),
            $session->writeRefused() => $session->unavailable() ?? PreviewRendererUnavailable::create(),
            default => $cause,
        };
    }

    /**
     * @param callable(string): bool $onBytes
     */
    private function unsealInto(string $scopeId, callable $onBytes): void
    {
        $sealed = $this->storage->open($scopeId);
        $plaintext = WriteCallbackStream::open($onBytes);

        try {
            $this->encryptor->unseal(
                EncryptionScopeId::forDocument($scopeId),
                $sealed,
                $plaintext,
                UploadEvidence::ORIGINAL_ASSOCIATED_DATA,
            );
        } finally {
            \fclose($plaintext);
            \fclose($sealed);
        }
    }

    /**
     * The document has no preview. Logged with its reason, which the answer does not carry: an operator can tell a
     * scanned letter filed as an image from a PDF that hit a rendering limit, and a caller cannot.
     */
    private function unavailable(string $documentId, int $page, string $reason): PreviewUnavailable
    {
        $this->logger->notice('A document page could not be previewed.', [
            'documentId' => $documentId,
            'page' => $page,
            'reason' => $reason,
        ]);

        return PreviewUnavailable::because($reason);
    }

    private function refusal(string $documentId, string $reason, ?Throwable $cause = null): Throwable
    {
        if ($this->isErased($documentId)) {
            return DocumentGone::create();
        }

        $this->logger->error('A document could not be read for its preview and the preview was refused.', [
            'documentId' => $documentId,
            'reason' => $reason,
        ]);

        return 'key-destroyed' === $reason ? DocumentGone::create() : DocumentIntegrityFailure::create($cause);
    }

    /**
     * Re-reads the row: `findById` refreshes it, so this is the state now and not the snapshot the view began with.
     */
    private function isErased(string $documentId): bool
    {
        try {
            $document = $this->documents->findById($this->tenant->organizationId(), $documentId);
        } catch (Throwable) {
            // A failed re-read must not replace the outcome being translated or silence its alarm: the row is taken
            // as not erased, which errs toward the alarm. Nothing of the failure is logged — it may quote the id.
            return false;
        }

        return $document instanceof Document && DocumentState::Erased === $document->state();
    }
}
