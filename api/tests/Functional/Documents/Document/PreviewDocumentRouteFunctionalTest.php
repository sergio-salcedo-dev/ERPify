<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Documents\Document;

use Erpify\Documents\Document\Application\Preview\PreviewDocument;
use Erpify\Documents\Document\Application\Read\ErasureLedgerOverride;
use Erpify\Documents\Document\Domain\DocumentState;
use Erpify\Documents\Document\Domain\Exception\DocumentGone;
use Erpify\Documents\Document\Domain\Exception\InvalidPreviewPage;
use Erpify\Documents\Document\Domain\Exception\PreviewPageNotFound;
use Erpify\Documents\Document\Domain\Exception\PreviewRendererUnavailable;
use Erpify\Documents\Document\Domain\Exception\PreviewUnavailable;
use Erpify\Documents\Document\Domain\Preview\PreviewPolicy;
use Erpify\Documents\Document\Infrastructure\Controller\PreviewDocumentController;
use Erpify\Documents\Document\Infrastructure\Http\PreviewRetryAfter;
use Erpify\Documents\Document\Infrastructure\Http\UploadRoutes;
use Erpify\Documents\Document\Infrastructure\Security\DocumentPermission;
use Erpify\Shared\Uuid\Domain\Uuid;
use Erpify\Tests\Double\Erasure\InactiveErasureLedgerOverride;
use Erpify\Tests\Double\Renderer\FakePageRenderer;
use Erpify\Tests\Functional\AuthenticatesFunctionalRequests;
use Erpify\Tests\Support\Database\OwnerConnection;
use Erpify\Tests\Support\Dig;
use Erpify\Tests\Unit\Documents\Document\Infrastructure\Http\RecordingTimeBudget;
use Override;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use ReflectionClass;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouterInterface;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * `GET /api/v1/documents/{id}/preview/{page}` through the kernel, against real Postgres, the real sealer and the
 * real images pipeline, with the scripted renderer: who may call it, what it answers for each refusal, the headers a
 * browser would honour, the derivative a first view keeps and the audit row of every view. The use case's own
 * matrix is `PreviewDocumentFunctionalTest`.
 *
 * @internal
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects") the route, its audit, its storage and its session
 * @SuppressWarnings("PHPMD.TooManyPublicMethods") each public method is one independent answer of the route
 * @SuppressWarnings("PHPMD.TooManyMethods") the same
 * @SuppressWarnings("PHPMD.ExcessiveClassLength") the same
 */
#[CoversClass(PreviewDocumentController::class)]
#[CoversClass(InvalidPreviewPage::class)]
#[CoversClass(PreviewUnavailable::class)]
#[CoversClass(PreviewPageNotFound::class)]
#[CoversClass(PreviewRendererUnavailable::class)]
#[CoversClass(PreviewRetryAfter::class)]
final class PreviewDocumentRouteFunctionalTest extends WebTestCase
{
    use AuthenticatesFunctionalRequests;
    use PlantsPreviewableDocuments;

    private KernelBrowser $client;

    #[Override]
    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->client->disableReboot();
        $this->enterOrganization();
        $this->beginPreviewCase();
    }

    protected function tearDown(): void
    {
        $this->endPreviewCase();
        parent::tearDown();
    }

    #[Test]
    public function anAdministratorViewsAPageAsAnInertImageAndTheViewIsAuditedWithItsPage(): void
    {
        $this->authenticateAdminClient($this->client);
        $id = $this->fileReadyDocument($this->pdf());

        $this->get($id, '2');

        $response = $this->client->getResponse();
        $this->assertSame(Response::HTTP_OK, $response->getStatusCode(), (string) $response->getContent());

        $body = (string) $response->getContent();
        $dimensions = \getimagesizefromstring($body);
        $this->assertIsArray($dimensions, 'the body is an image');
        $this->assertSame([120, 170], [$dimensions[0], $dimensions[1]]);

        $headers = $response->headers;
        $this->assertSame($dimensions['mime'], $headers->get('Content-Type'));
        $this->assertSame((string) \strlen($body), $headers->get('Content-Length'));
        $this->assertSame('inline', $headers->get('Content-Disposition'));
        $this->assertSame('nosniff', $headers->get('X-Content-Type-Options'));
        $this->assertSame('same-origin', $headers->get('Cross-Origin-Resource-Policy'));
        // Under dev and test the web profiler appends to any CSP; the policy is exact up to what it appends.
        $directives = \array_map(trim(...), \explode(';', (string) $headers->get('Content-Security-Policy')));
        $this->assertSame(["default-src 'none'", 'sandbox'], \array_slice($directives, 0, 2));
        // The stateful firewall's session listener adds its own directives around the one the controller sets.
        $this->assertSame('max-age=0, must-revalidate, no-store, private', $headers->get('Cache-Control'));
        $this->assertFalse($headers->has('ETag'));
        $this->assertFalse($headers->has('Last-Modified'));

        $this->assertSame(
            [['action' => PreviewDocument::AUDIT_ACTION, 'level' => 'security', 'page' => 2]],
            $this->auditTrail($id),
        );
        $this->assertSame(0, $this->genericRows(), 'the generic row yields to the canonical one');
        $this->assertSame([2], \array_column($this->derivativesOf($id), 'part'), 'the page is kept, by its number');
    }

    #[Test]
    public function aSecondViewReusesTheKeptPageWithoutTouchingTheOriginalAndIsAuditedAgain(): void
    {
        $this->authenticateAdminClient($this->client);
        $id = $this->fileReadyDocument($this->pdf());

        $this->get($id, '1');
        $first = (string) $this->client->getResponse()->getContent();
        $this->assertSame(1, FakePageRenderer::rendered());

        // The original is now unreadable: a second view that touched it would answer 500.
        $this->flipAByteOfTheFinalObject($id);
        $this->get($id, '1');

        $this->assertStatus(Response::HTTP_OK);
        $this->assertSame($first, (string) $this->client->getResponse()->getContent());
        $this->assertSame(1, FakePageRenderer::rendered(), 'rendered once, on the first view');
        $this->assertCount(1, $this->derivativesOf($id));
        $this->assertSame(2, $this->previewRows($id), 'every view is audited, a reused one too');
    }

    #[Test]
    public function eachPageIsItsOwnDerivativeAndItsOwnImage(): void
    {
        $this->authenticateAdminClient($this->client);
        $id = $this->fileReadyDocument($this->pdf());

        $this->get($id, '1');
        $one = (string) $this->client->getResponse()->getContent();
        $this->get($id, '2');
        $two = (string) $this->client->getResponse()->getContent();

        $this->assertNotSame($one, $two);
        $this->assertSame([1, 2], \array_column($this->derivativesOf($id), 'part'));
    }

    #[Test]
    public function aManagerWhoMayFileEvidenceMayNotPreviewItAndNothingIsRenderedOrWritten(): void
    {
        $this->authenticateClient($this->client);
        $id = $this->fileReadyDocument($this->pdf());

        $this->get($id, '1');

        $this->assertStatus(Response::HTTP_FORBIDDEN);
        $this->assertNothingHappened($id);
    }

    #[Test]
    public function aCallerWithNoSessionIsRefusedAsUnauthenticated(): void
    {
        $this->get(Uuid::generate(), '1');

        $this->assertStatus(Response::HTTP_UNAUTHORIZED);
    }

    #[Test]
    public function aMalformedIdIsABadRequestAndAnUnknownOneIsNotFound(): void
    {
        $this->authenticateAdminClient($this->client);

        $this->get('not-a-uuid', '1');
        $this->assertProblem(Response::HTTP_BAD_REQUEST, 'invalid-uuid');

        $this->get(Uuid::generate(), '1');
        $this->assertProblem(Response::HTTP_NOT_FOUND, 'document-not-found');
        $this->assertSame(0, $this->previewRows());
    }

    #[Test]
    #[DataProvider('provideAPageThatIsNotAWholeNumberInRangeIsABadRequestBeforeAnyLookupCases')]
    public function aPageThatIsNotAWholeNumberInRangeIsABadRequestBeforeAnyLookup(string $page): void
    {
        $this->authenticateAdminClient($this->client);

        // An id no row has: a lookup would answer 404, so the 400 proves the page is judged first.
        $this->get(Uuid::generate(), $page);

        $this->assertProblem(Response::HTTP_BAD_REQUEST, InvalidPreviewPage::TYPE);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideAPageThatIsNotAWholeNumberInRangeIsABadRequestBeforeAnyLookupCases(): iterable
    {
        yield 'zero' => ['0'];
        yield 'past the last previewed page' => [(string) (PreviewPolicy::MAX_PAGES + 1)];
        yield 'a leading zero' => ['01'];
        yield 'a sign' => ['-1'];
        yield 'not a number' => ['first'];
        yield 'a fraction' => ['1.5'];
        yield 'three digits' => ['100'];
        yield 'a trailing newline' => ['1%0A'];
    }

    #[Test]
    public function aDocumentThatIsNotReadyIsAConflictAndAnErasedOneIsGone(): void
    {
        $this->authenticateAdminClient($this->client);

        $this->get($this->plantDocument(Uuid::generate(), DocumentState::Quarantined), '1');
        $this->assertProblem(Response::HTTP_CONFLICT, 'document-not-readable');

        $this->get($this->plantDocument(Uuid::generate(), DocumentState::Erased), '1');
        $this->assertProblem(Response::HTTP_GONE, 'gone');
        $this->assertSame(0, $this->previewRows());
        $this->assertSame(0, FakePageRenderer::opened());
    }

    #[Test]
    public function anErasedDocumentIsGoneEvenWhileItsKeptPageStillExists(): void
    {
        $this->authenticateAdminClient($this->client);
        $id = $this->fileReadyDocument($this->pdf());
        $this->get($id, '1');
        $this->assertStatus(Response::HTTP_OK);

        // The erasure committed and the release sweep has not run yet: the derivative row and its bytes are there.
        $this->connection()->executeStatement(
            "UPDATE document SET state = 'erased' WHERE id = CAST(:id AS UUID)",
            ['id' => $id],
        );
        $this->get($id, '1');

        $this->assertProblem(Response::HTTP_GONE, 'gone');
        $this->assertCount(1, $this->derivativesOf($id));
        $this->assertSame(1, $this->previewRows($id), 'the refused view writes no row');
    }

    #[Test]
    public function anOriginalThatIsNotAPdfHasNoPreviewAndNeverLeavesTheProcess(): void
    {
        $this->authenticateAdminClient($this->client);
        $id = $this->fileReadyDocument("\x89PNG\r\n\x1a\n" . \random_bytes(5_000));

        $this->get($id, '1');

        $this->assertProblem(Response::HTTP_NOT_FOUND, PreviewUnavailable::TYPE);
        $this->assertStringNotContainsString('not-a-pdf', $this->body(), 'the reason is for the log');
        $this->assertNothingHappened($id);
    }

    #[Test]
    public function aPagePastTheLastOneIsNotFoundUnderItsOwnType(): void
    {
        $this->authenticateAdminClient($this->client);
        $id = $this->fileReadyDocument($this->pdf());
        FakePageRenderer::documentsHavePages(2);

        $this->get($id, '3');

        $this->assertProblem(Response::HTTP_NOT_FOUND, PreviewPageNotFound::TYPE);
        $this->assertFalse($this->client->getResponse()->headers->has('Retry-After'), 'a 404 names no delay');
        $this->assertSame([], $this->derivativesOf($id));
        $this->assertSame(0, $this->previewRows());
    }

    #[Test]
    #[DataProvider('provideAPdfTheRendererCannotTurnIntoAPageHasNoPreviewCases')]
    public function aPdfTheRendererCannotTurnIntoAPageHasNoPreview(string $mode): void
    {
        $this->authenticateAdminClient($this->client);
        $id = $this->fileReadyDocument($this->pdf());
        $objects = $this->storedImageObjects();
        FakePageRenderer::script($mode);

        $this->get($id, '1');

        $this->assertProblem(Response::HTTP_NOT_FOUND, PreviewUnavailable::TYPE);
        $this->assertStringNotContainsString('<script>', $this->body());
        $this->assertSame([], $this->derivativesOf($id));
        $this->assertSame($objects, $this->storedImageObjects(), 'nothing of a refused rendering is kept');
        $this->assertSame(0, $this->previewRows());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideAPdfTheRendererCannotTurnIntoAPageHasNoPreviewCases(): iterable
    {
        yield 'a damaged or encrypted PDF' => ['not-renderable'];
        yield 'a PDF past a rendering limit' => ['limit'];
        yield 'an answer that is not an image' => ['garbage'];
    }

    #[Test]
    #[DataProvider('provideAnUnreachableRendererIsAServiceUnavailableCases')]
    public function anUnreachableRendererIsAServiceUnavailable(string $mode): void
    {
        $this->authenticateAdminClient($this->client);
        $id = $this->fileReadyDocument($this->pdf());
        FakePageRenderer::script($mode);

        $this->get($id, '1');

        $this->assertProblem(Response::HTTP_SERVICE_UNAVAILABLE, PreviewRendererUnavailable::TYPE);
        $this->assertSame(
            (string) PreviewPolicy::RETRY_AFTER_SECONDS,
            $this->client->getResponse()->headers->get('Retry-After'),
            'the caller is told when to come back',
        );
        $this->assertSame([], $this->derivativesOf($id));
        $this->assertSame(0, $this->previewRows());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideAnUnreachableRendererIsAServiceUnavailableCases(): iterable
    {
        yield 'the renderer cannot be reached' => ['down'];
        yield 'the renderer stops taking the original' => ['refuse-bytes'];
    }

    #[Test]
    public function anAlteredOriginalIsAnIntegrityFailureAndIsNeverRendered(): void
    {
        $this->authenticateAdminClient($this->client);
        $id = $this->fileReadyDocument($this->pdf(100_000));
        $this->flipAByteOfTheFinalObject($id);

        $this->get($id, '1');

        $this->assertProblem(Response::HTTP_INTERNAL_SERVER_ERROR, 'document-integrity-failure');
        $this->assertSame(0, FakePageRenderer::rendered());
        $this->assertSame(0, $this->previewRows());
    }

    #[Test]
    public function theFungibleImageRouteStillRefusesTheKeptPage(): void
    {
        $this->authenticateAdminClient($this->client);
        $id = $this->fileReadyDocument($this->pdf());
        $this->get($id, '1');
        $derivative = $this->derivativesOf($id)[0]['id'] ?? $this->fail('the page was not kept');

        $this->client->request(Request::METHOD_GET, '/api/v1/images/' . $derivative);

        $this->assertStatus(Response::HTTP_NOT_FOUND);
    }

    #[Test]
    public function aHeadRequestIsRefusedBeforeAnythingIsRenderedOrAudited(): void
    {
        $this->authenticateAdminClient($this->client);
        $id = $this->fileReadyDocument($this->pdf());

        $this->client->request(Request::METHOD_HEAD, '/api/v1/documents/' . $id . '/preview/1');

        $this->assertStatus(Response::HTTP_METHOD_NOT_ALLOWED);
        $this->assertNothingHappened($id);
    }

    #[Test]
    public function anUpperCasedIdIsServedKeptAndAuditedUnderTheCanonicalId(): void
    {
        $this->authenticateAdminClient($this->client);
        $id = $this->fileReadyDocument($this->pdf());

        $this->get(\strtoupper($id), '1');

        $this->assertStatus(Response::HTTP_OK);
        $this->assertSame(1, $this->previewRows($id));
        $this->assertCount(1, $this->derivativesOf($id));
    }

    #[Test]
    public function whileReadsAreSwitchedOffTheRouteIsNotFoundAndRendersNothing(): void
    {
        $id = $this->fileReadyDocument($this->pdf());

        try {
            $this->controller(readEnabled: false)(new Request(), $id, '1');
            $this->fail('A closed read switch must refuse the preview.');
        } catch (NotFoundHttpException) {
            $this->assertNothingHappened($id);
        }
    }

    #[Test]
    public function whileTheErasureLedgerOverrideIsSetEveryPreviewIsGoneWhateverTheSwitchSays(): void
    {
        $id = $this->fileReadyDocument($this->pdf());
        $override = new class implements ErasureLedgerOverride {
            #[Override]
            public function isActive(): bool
            {
                return true;
            }
        };

        foreach ([true, false] as $readEnabled) {
            try {
                $this->controller($readEnabled, $override)(new Request(), $id, '1');
                $this->fail('An active ledger override must refuse the preview.');
            } catch (DocumentGone) {
                $this->assertNothingHappened($id);
            }
        }
    }

    #[Test]
    public function theRequestIsGivenItsOwnTimeBudgetBeforeTheRender(): void
    {
        $id = $this->fileReadyDocument($this->pdf());
        $budget = new RecordingTimeBudget();

        $response = $this->controller(budget: $budget)(new Request(), $id, '1');

        $this->assertSame(Response::HTTP_OK, $response->getStatusCode(), (string) $response->getContent());
        $this->assertSame([PreviewPolicy::REQUEST_BUDGET_SECONDS], $budget->armed());
    }

    #[Test]
    public function theRouteIsDeclaredGatedAuditedByItsUseCaseAndNamedOutsideTheAuditOptOut(): void
    {
        $router = self::getContainer()->get(RouterInterface::class);
        $this->assertInstanceOf(RouterInterface::class, $router);
        $route = $router->getRouteCollection()->get(UploadRoutes::PREVIEW);

        $this->assertInstanceOf(Route::class, $route, 'the route is registered whatever the switch says');
        $this->assertSame('/api/v1/documents/{id}/preview/{page}', $route->getPath());
        $this->assertSame(['GET'], $route->getMethods());
        $this->assertTrue($route->getDefault('_audit_canonical'));
        $this->assertStringStartsNotWith('shared_', UploadRoutes::PREVIEW);

        $grants = (new ReflectionClass(PreviewDocumentController::class))->getAttributes(IsGranted::class);
        $this->assertCount(1, $grants);
        $this->assertSame(DocumentPermission::DOWNLOAD, $grants[0]->newInstance()->attribute);
    }

    /**
     * @SuppressWarnings("PHPMD.BooleanArgumentFlag") the flag is the controller's own switch parameter
     */
    private function controller(
        bool $readEnabled = true,
        ?ErasureLedgerOverride $override = null,
        ?RecordingTimeBudget $budget = null,
    ): PreviewDocumentController {
        return new PreviewDocumentController(
            $this->service(PreviewDocument::class),
            $override ?? new InactiveErasureLedgerOverride(),
            $budget ?? new RecordingTimeBudget(),
            $readEnabled,
        );
    }

    private function assertNothingHappened(string $documentId): void
    {
        $this->assertSame(0, FakePageRenderer::opened(), 'nothing was sent to the renderer');
        $this->assertSame([], $this->derivativesOf($documentId));
        $this->assertSame(0, $this->previewRows());
    }

    private function assertProblem(int $status, string $type): void
    {
        $this->assertStatus($status);
        $decoded = \json_decode($this->body(), true);
        $this->assertIsArray($decoded);
        $this->assertSame($type, Dig::value($decoded, 'type'));
    }

    private function assertStatus(int $expected): void
    {
        $this->assertSame($expected, $this->client->getResponse()->getStatusCode(), $this->body());
    }

    private function body(): string
    {
        return (string) $this->client->getResponse()->getContent();
    }

    private function get(string $id, string $page): void
    {
        $this->client->request(Request::METHOD_GET, '/api/v1/documents/' . $id . '/preview/' . $page);
    }

    /**
     * @return list<array{action: string, level: string, page: mixed}>
     */
    private function auditTrail(string $documentId): array
    {
        $trail = [];
        $rows = OwnerConnection::beside($this->connection())->fetchAllAssociative(
            'SELECT action, level, metadata FROM audit_log WHERE resource_id = CAST(:id AS UUID) '
            . "AND resource_type = 'Document' ORDER BY occurred_on",
            ['id' => $documentId],
        );

        foreach ($rows as $row) {
            $metadata = \json_decode($this->stringOf($row['metadata'] ?? '{}'), true);
            $trail[] = [
                'action' => $this->stringOf($row['action'] ?? null),
                'level' => $this->stringOf($row['level'] ?? null),
                'page' => \is_array($metadata) ? ($metadata['page'] ?? null) : null,
            ];
        }

        return $trail;
    }

    private function genericRows(): int
    {
        return $this->intOf(OwnerConnection::beside($this->connection())->fetchOne(
            "SELECT COUNT(*) FROM audit_log WHERE action = 'ROUTE_DOCUMENTS_PREVIEW'",
        ));
    }
}
