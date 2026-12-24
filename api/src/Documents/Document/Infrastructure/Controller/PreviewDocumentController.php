<?php

declare(strict_types=1);

namespace Erpify\Documents\Document\Infrastructure\Controller;

use Erpify\Documents\Document\Application\Preview\PreviewDocument;
use Erpify\Documents\Document\Application\Read\ErasureLedgerOverride;
use Erpify\Documents\Document\Application\Upload\UploadTimeBudget;
use Erpify\Documents\Document\Domain\Exception\DocumentGone;
use Erpify\Documents\Document\Domain\Exception\InvalidPreviewPage;
use Erpify\Documents\Document\Domain\Preview\PreviewPolicy;
use Erpify\Documents\Document\Infrastructure\Http\UploadRoutes;
use Erpify\Documents\Document\Infrastructure\Security\DocumentPermission;
use Erpify\Shared\Images\Infrastructure\Http\ImageBodyIsolationHeaders;
use Erpify\Shared\Uuid\Domain\Uuid;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\MethodNotAllowedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * `GET /api/v1/documents/{id}/preview/{page}`: one of the first pages of a `Ready` document as an image, rendered on
 * its first view and kept. Gated by `document.download`, the permission of the original's own read — a page of a
 * document is that document's content — which only the ADMIN wildcard carries.
 *
 * It answers as the content route does, in the same order: 410 `gone` while the erasure ledger's override is set,
 * 404 `not-found` while `documents.read_enabled` is false, both after the firewall and the voter and before any
 * lookup. The whole page is in hand, verified and audited before the response is built ({@see PreviewDocument}), so
 * every refusal is a Problem Details answer and the body is never a partial image.
 *
 * The body is an image a browser renders on the origin that also serves the PWA, so it carries the isolation headers
 * of every image route plus `nosniff`, and its media type is the images pipeline's own, never the renderer's claim.
 * `no-store`: a view is audited and an erasure must end the page, and a cached copy would be a view nobody recorded
 * of a page nobody can recall. `Range` is ignored and no validator is emitted.
 *
 * The route sets `_audit_canonical`: the use case writes the row, so the generic access-log hook must not add a
 * thinner one. Its name must not start with `shared_`, the prefix that policy skips.
 */
#[Route(
    '/documents/{id}/preview/{page}',
    name: UploadRoutes::PREVIEW,
    defaults: ['_audit_canonical' => true],
    methods: ['GET'],
)]
#[IsGranted(DocumentPermission::DOWNLOAD)]
final readonly class PreviewDocumentController
{
    /** A whole number with no sign, no leading zero and no more digits than the largest page has. */
    private const string PAGE_PATTERN = '/^[1-9]\d?$/D';

    public function __construct(
        private PreviewDocument $previewDocument,
        private ErasureLedgerOverride $ledgerOverride,
        private UploadTimeBudget $timeBudget,
        #[Autowire(param: 'documents.read_enabled')]
        private bool $readEnabled,
    ) {
    }

    public function __invoke(Request $request, string $id, string $page): Response
    {
        // The router pairs a GET route with HEAD, whose body is dropped after the fact: a first view would render
        // and a row would record a view that delivered nothing. Refused before either.
        if ($request->isMethod(Request::METHOD_HEAD)) {
            throw new MethodNotAllowedHttpException([Request::METHOD_GET]);
        }

        // Malformed request targets (400), answered before any lookup.
        Uuid::ensure($id);

        if (1 !== \preg_match(self::PAGE_PATTERN, $page)) {
            throw InvalidPreviewPage::create();
        }

        // First, whatever the switch says: while a restore proceeds without the erasure ledger, nothing is served.
        if ($this->ledgerOverride->isActive()) {
            throw DocumentGone::create();
        }

        if (!$this->readEnabled) {
            throw new NotFoundHttpException();
        }

        // A first view unseals the whole original and waits for the renderer, and nothing below writes to the
        // session: release its lock now, or every other request of the same caller waits behind this one.
        if ($request->hasSession() && $request->getSession()->isStarted()) {
            $request->getSession()->save();
        }

        $this->timeBudget->arm(PreviewPolicy::REQUEST_BUDGET_SECONDS);

        $preview = $this->previewDocument->open($id, (int) $page);

        $response = new Response($preview->bytes);
        $response->headers->set('Content-Type', $preview->mediaType);
        $response->headers->set('Content-Length', (string) \strlen($preview->bytes));
        $response->headers->set('Content-Disposition', 'inline');
        $response->headers->set('X-Content-Type-Options', 'nosniff');
        $response->headers->set('Cache-Control', 'no-store');
        ImageBodyIsolationHeaders::applyTo($response);

        return $response;
    }
}
