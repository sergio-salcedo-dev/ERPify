<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Gate;

use Erpify\Backoffice\Bank\Application\Resource\BankCountResource;
use Erpify\Backoffice\Bank\Application\Resource\BankDetailResource;
use Erpify\Backoffice\Bank\Application\Resource\BankListResource;
use Erpify\Iam\Session\Application\Resource\SessionResource;
use Erpify\Shared\Http\Infrastructure\Responder\BareResourceResponder;
use Erpify\Shared\Http\Infrastructure\Responder\ResourceResponder;
use Erpify\Shared\Images\Application\Resource\HeldImageResource;
use Erpify\Shared\Search\Application\Http\SearchQuery;
use Erpify\Shared\Search\Domain\Page;
use Erpify\Shared\Search\Infrastructure\Http\SearchResponder;
use Erpify\Tests\Functional\AuthenticatesFunctionalRequests;
use Erpify\Tests\Support\Dig;
use Erpify\Tests\Support\OpenApi\CommittedDocument;
use Erpify\Tests\Support\OpenApi\ResourceSample;
use Erpify\Tests\Support\OpenApi\SharedSchemas;
use Override;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Holds whole documented operations — envelope included — to what the application answers.
 *
 * {@see DocumentedSchemaConformanceTest} checks one component at a time, and no component is the `data`
 * envelope: the generator writes that by hand around each resource. So the real responders are handed a
 * resource, a collection (an empty one too) and a page (an empty one, with null cursors, too), and what they
 * write is validated against the response schema of an operation that states that envelope. The answers that
 * carry no envelope go through their own responder and are held the same way.
 *
 * A handful of operations are then driven end to end through the kernel — a create, a read, two searches,
 * who-am-I, the bank total, the health probes, a refusal carrying violations, a delete — and each live body is
 * validated against what `paths.*.responses` states for that status. That is the one place the chain route → action → responder →
 * document is exercised as a whole.
 *
 * It samples: the operations named here are proved, the rest are held by the per-component test and the
 * freshness gate. A header is never checked.
 *
 * @internal
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects") the responders, the resources they are handed and the client
 */
#[CoversNothing]
final class DocumentedOperationConformanceTest extends WebTestCase
{
    use AuthenticatesFunctionalRequests;

    private const string API_ROOT = __DIR__ . '/../../..';

    private const string BANKS = '/api/v1/backoffice/banks';

    /** @var array<string, string> operation to path */
    private const array HEALTH_PROBES = [
        'backoffice_health' => '/api/v1/backoffice/health',
        'backoffice_health_database' => '/api/v1/backoffice/health/database',
        'frontoffice_health' => '/api/v1/health',
    ];

    private KernelBrowser $client;

    private CommittedDocument $document;

    #[Override]
    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->client->disableReboot();
        $this->document = CommittedDocument::atApiRoot(self::API_ROOT);
    }

    #[Test]
    public function theRealRespondersWriteTheEnvelopesTheDocumentStates(): void
    {
        $resourceResponder = self::getContainer()->get(ResourceResponder::class);
        $searchResponder = self::getContainer()->get(SearchResponder::class);
        $this->assertInstanceOf(ResourceResponder::class, $resourceResponder);
        $this->assertInstanceOf(SearchResponder::class, $searchResponder);
        $sample = new ResourceSample();
        $row = $sample->of(BankListResource::class);

        $this->assertDocumented(
            'backoffice_bank_get',
            $resourceResponder->respond($sample->of(BankDetailResource::class)),
        );
        $this->assertDocumented(
            'iam_my_sessions',
            $resourceResponder->respondCollection([$sample->of(SessionResource::class)]),
        );
        $this->assertDocumented('iam_my_sessions', $resourceResponder->respondCollection([]));
        $this->assertDocumented(
            'backoffice_bank_search',
            $searchResponder->respond(
                new Page([$row, $row], true, true, 2, 'next-cursor', 'prev-cursor'),
                new SearchQuery(),
                'backoffice_bank_search',
            ),
        );
        $this->assertDocumented(
            'backoffice_bank_search',
            $searchResponder->respond(Page::empty(), new SearchQuery(), 'backoffice_bank_search'),
        );
    }

    #[Test]
    public function theBareResponderWritesTheResourceItself(): void
    {
        $responder = self::getContainer()->get(BareResourceResponder::class);
        $this->assertInstanceOf(BareResourceResponder::class, $responder);
        $image = new HeldImageResource('018f0000-0000-7000-8000-000000000001');

        $this->assertDocumented('backoffice_bank_count', $responder->respond(new BankCountResource(0)));
        $this->assertDocumented('backoffice_bank_logo_set', $responder->respond($image));
        $this->assertDocumented('backoffice_user_avatar_set', $responder->respond($image));
    }

    #[Test]
    public function liveOperationsAnswerWhatTheDocumentStatesForThem(): void
    {
        $this->authenticateAdminClient($this->client);
        $suffix = \strtoupper(\bin2hex(\random_bytes(4)));

        $created = $this->call(Request::METHOD_POST, self::BANKS, [
            'name' => 'Contract Probe ' . $suffix,
            'shortName' => 'CP' . $suffix,
        ]);
        $this->assertDocumented('backoffice_bank_create', $created, Response::HTTP_CREATED);
        $id = Dig::string(\json_decode((string) $created->getContent(), true, 512, JSON_THROW_ON_ERROR), 'data', 'id');

        try {
            $read = $this->call(Request::METHOD_GET, self::BANKS . '/' . $id);
            $searched = $this->call(Request::METHOD_GET, self::BANKS . '?limit=1');
            $this->assertDocumented('backoffice_bank_get', $read);
            $this->assertDocumented('backoffice_bank_search', $searched);
            $this->assertDocumented(
                'backoffice_user_search',
                $this->call(Request::METHOD_GET, '/api/v1/backoffice/users'),
            );
            $this->assertDocumented('iam_me', $this->call(Request::METHOD_GET, '/api/v1/me'));
            $this->assertDocumented('backoffice_bank_count', $this->call(Request::METHOD_GET, self::BANKS . '/count'));

            foreach (self::HEALTH_PROBES as $operationId => $path) {
                $this->assertDocumented($operationId, $this->call(Request::METHOD_GET, $path));
            }

            $this->assertARefusalCarryingViolations($this->call(Request::METHOD_POST, self::BANKS, ['name' => '']));
        } finally {
            $deleted = $this->call(Request::METHOD_DELETE, self::BANKS . '/' . $id);
        }

        $this->assertSame(Response::HTTP_NO_CONTENT, $deleted->getStatusCode(), (string) $deleted->getContent());
        $this->assertArrayHasKey(
            (string) Response::HTTP_NO_CONTENT,
            Dig::array($this->document->operations(), 'backoffice_bank_delete', 'operation', 'responses'),
        );
    }

    /**
     * @param array<string, mixed>|null $json
     */
    private function call(string $method, string $uri, ?array $json = null): Response
    {
        $this->client->request(
            $method,
            $uri,
            server: ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'],
            content: null === $json ? null : \json_encode($json, JSON_THROW_ON_ERROR),
        );

        return $this->client->getResponse();
    }

    private function assertDocumented(string $operationId, Response $response, int $status = Response::HTTP_OK): void
    {
        $content = (string) $response->getContent();

        $this->assertSame($status, $response->getStatusCode(), $operationId . ': ' . $content);
        $this->assertSame(
            [],
            $this->document->responseViolationsOf(
                $operationId,
                $status,
                Dig::array(\json_decode($content, true, 512, JSON_THROW_ON_ERROR)),
            ),
            $operationId . ' answered what the document does not state: ' . $content,
        );
    }

    private function assertARefusalCarryingViolations(Response $response): void
    {
        $content = (string) $response->getContent();
        $problem = Dig::array(\json_decode($content, true, 512, JSON_THROW_ON_ERROR));

        $this->assertSame(Response::HTTP_UNPROCESSABLE_ENTITY, $response->getStatusCode(), $content);
        $this->assertSame('application/problem+json', $response->headers->get('Content-Type'));
        $this->assertNotEmpty(Dig::array($problem, 'violations'), $content);
        $this->assertSame([], $this->document->violationsOf($problem, SharedSchemas::PROBLEM), $content);
    }
}
