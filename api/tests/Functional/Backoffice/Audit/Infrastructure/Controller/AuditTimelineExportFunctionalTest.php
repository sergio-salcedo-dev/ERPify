<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Backoffice\Audit\Infrastructure\Controller;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Erpify\Backoffice\Audit\Application\Export\AuditTimelineCsv;
use Erpify\Backoffice\Audit\Application\Export\ExportAuditTimeline;
use Erpify\Backoffice\Audit\Infrastructure\Controller\AuditTimelineExportController;
use Erpify\Backoffice\Audit\Infrastructure\Security\AuditExportThrottle;
use Erpify\Shared\Clock\Domain\SystemClock;
use Erpify\Shared\Search\Domain\Filter;
use Erpify\Shared\Search\Domain\Filters;
use Erpify\Shared\Search\Domain\SearchCriteria;
use Erpify\Tests\Functional\AuthenticatesFunctionalRequests;
use Erpify\Tests\Functional\Backoffice\Audit\Infrastructure\SeedsAuditTimelineRows;
use Override;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The export route over real Postgres: the file, its headers, the row that records it and every refusal that has to
 * come before the first byte.
 *
 * @internal
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 */
#[CoversClass(AuditTimelineExportController::class)]
#[CoversClass(AuditExportThrottle::class)]
#[CoversClass(ExportAuditTimeline::class)]
final class AuditTimelineExportFunctionalTest extends WebTestCase
{
    use AuthenticatesFunctionalRequests;
    use SeedsAuditTimelineRows;

    private const string PATH = '/api/v1/backoffice/audit/timeline/export';

    private const string FILTER = '?filters[0][field]=correlationId&filters[0][operator]=eq&filters[0][value]='
        . self::CORRELATION_ID;

    private KernelBrowser $client;

    private Connection $connection;

    #[Override]
    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->client->disableReboot();
        $connection = self::getContainer()->get(Connection::class);
        $this->assertInstanceOf(Connection::class, $connection);
        $this->connection = $connection;
        $this->cleanUp();
    }

    protected function tearDown(): void
    {
        $this->cleanUp();
        parent::tearDown();
    }

    #[Test]
    public function aReaderOfTheTrailDownloadsTheMatchingRowsAsAnInertAttachment(): void
    {
        $this->seedRows($this->connection, 3);
        $this->authenticateClient($this->client);

        $this->client->request(Request::METHOD_GET, self::PATH . self::FILTER);

        $response = $this->client->getResponse();
        $body = $this->client->getInternalResponse()->getContent();
        $this->assertSame(Response::HTTP_OK, $response->getStatusCode(), $body);
        $lines = \explode("\r\n", $body);
        $this->assertCount(5, $lines);
        $csv = new AuditTimelineCsv();
        $this->assertSame(\rtrim($csv->header()), $lines[0]);
        $this->assertStringContainsString(',2026-03-01T00:00:03.000000+00:00,security,ROW_3,user,', $lines[1]);
        $this->assertStringContainsString(',ROW_1,', $lines[3]);
        $this->assertSame('', $lines[4]);

        $headers = $response->headers;
        $this->assertSame('text/csv; charset=utf-8', $headers->get('Content-Type'));
        $this->assertSame((string) \strlen($body), $headers->get('Content-Length'));
        $this->assertSame(
            'attachment; filename="audit-trail-' . SystemClock::now()->format('Y-m-d') . '.csv"',
            $headers->get('Content-Disposition'),
        );
        $this->assertSame('nosniff', $headers->get('X-Content-Type-Options'));
        $this->assertSame('same-origin', $headers->get('Cross-Origin-Resource-Policy'));
        $this->assertStringStartsWith("default-src 'none'; sandbox", (string) $headers->get('Content-Security-Policy'));
        $this->assertTrue($headers->hasCacheControlDirective('no-store'));
        $this->assertTrue($headers->hasCacheControlDirective('no-transform'));
    }

    #[Test]
    public function theExportLeavesOneCommittedRowNamingTheFieldAndNeverItsValue(): void
    {
        $this->seedRows($this->connection, 2);
        $this->authenticateClient($this->client);

        $this->client->request(Request::METHOD_GET, self::PATH . self::FILTER);

        $second = DriverManager::getConnection($this->connection->getParams());

        try {
            $rows = $second->fetchAllAssociative(
                'SELECT level, actor_type, resource_type, metadata FROM audit_log WHERE action = :action',
                ['action' => ExportAuditTimeline::AUDIT_ACTION],
            );
        } finally {
            $second->close();
        }

        $this->assertCount(1, $rows);
        $this->assertSame('security', $rows[0]['level'] ?? null);
        $this->assertSame('user', $rows[0]['actor_type'] ?? null);
        $this->assertNull($rows[0]['resource_type'] ?? null);
        $metadata = $rows[0]['metadata'] ?? null;
        $this->assertIsString($metadata);
        $this->assertSame(
            ['filters' => ['correlationId:eq'], 'exported_rows' => 2],
            \json_decode($metadata, true),
        );
    }

    #[Test]
    public function aRowWrittenBetweenTheRefusalPointAndTheTransferIsNotInTheFile(): void
    {
        $this->seedRows($this->connection, 120);
        $useCase = self::getContainer()->get(ExportAuditTimeline::class);
        $this->assertInstanceOf(ExportAuditTimeline::class, $useCase);

        $export = $useCase->open(new SearchCriteria(
            filters: new Filters(Filter::eq('correlationId', self::CORRELATION_ID)),
        ));
        $this->seedRows($this->connection, 1, from: 5000);
        $sent = '';
        $complete = $export->sendTo(static function (string $bytes) use (&$sent): void {
            $sent .= $bytes;
        });

        $this->assertTrue($complete);
        $this->assertSame($export->sizeBytes, \strlen($sent));
        $this->assertStringNotContainsString('ROW_5000', $sent);
        $this->assertSame(121, \substr_count($sent, "\r\n"));
    }

    #[Test]
    public function oneRowPastTheLimitIsAProblemAndNotAShorterFile(): void
    {
        $this->seedRows($this->connection, ExportAuditTimeline::MAX_ROWS + 1);
        $this->authenticateClient($this->client);

        $this->client->request(Request::METHOD_GET, self::PATH . self::FILTER);

        $this->assertProblem(Response::HTTP_UNPROCESSABLE_ENTITY, 'audit-export-too-large');
        $this->assertSame(0, $this->exportRows());

        $this->connection->executeStatement("DELETE FROM audit_log WHERE action = 'ROW_1'");
        $this->client->request(Request::METHOD_GET, self::PATH . self::FILTER);

        $response = $this->client->getResponse();
        $this->assertSame(Response::HTTP_OK, $response->getStatusCode(), (string) $response->getContent());
        $this->assertSame(
            ExportAuditTimeline::MAX_ROWS + 1,
            \substr_count($this->client->getInternalResponse()->getContent(), "\r\n"),
        );
    }

    #[Test]
    public function aFilterTheTimelineRefusesIsRefusedWithTheSameProblemAndRecordsNothing(): void
    {
        $this->authenticateClient($this->client);

        $this->client->request(
            Request::METHOD_GET,
            self::PATH . '?filters[0][field]=ip&filters[0][operator]=eq&filters[0][value]=127.0.0.1',
        );

        $this->assertProblem(Response::HTTP_UNPROCESSABLE_ENTITY, 'unknown-search-field');
        $this->assertSame(0, $this->exportRows());
    }

    #[Test]
    public function aHeadRequestIsRefusedAndRecordsNothing(): void
    {
        $this->authenticateClient($this->client);

        $this->client->request(Request::METHOD_HEAD, self::PATH . self::FILTER);

        $response = $this->client->getResponse();
        $this->assertSame(
            Response::HTTP_METHOD_NOT_ALLOWED,
            $response->getStatusCode(),
            (string) $response->getContent(),
        );
        $this->assertSame(0, $this->exportRows());
    }

    #[Test]
    public function theBudgetIsOneIdentitysAndItsRefusalSaysWhenToComeBack(): void
    {
        // The test cache pool is emptied after every request, so the budget is spent here and seen by the next one.
        $this->authenticateClient($this->client);
        $reader = $this->connection->fetchOne(
            'SELECT id FROM identity_user WHERE email = :email',
            ['email' => self::FUNCTIONAL_USER_EMAIL],
        );
        $this->assertIsString($reader);
        $throttle = self::getContainer()->get(AuditExportThrottle::class);
        $this->assertInstanceOf(AuditExportThrottle::class, $throttle);

        for ($export = 0; $export < 10; ++$export) {
            $throttle->spend(\strtoupper($reader), new Request());
        }

        $throttle->spend('0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a99', new Request());
        $this->client->request(Request::METHOD_GET, self::PATH . self::FILTER);

        $this->assertProblem(Response::HTTP_TOO_MANY_REQUESTS, 'rate-limited');
        $this->assertGreaterThan(0, (int) $this->client->getResponse()->headers->get('Retry-After'));
        $this->assertSame(0, $this->exportRows());
    }

    private function assertProblem(int $status, string $type): void
    {
        $response = $this->client->getResponse();
        $body = (string) $response->getContent();
        $this->assertSame($status, $response->getStatusCode(), $body);
        $this->assertStringStartsWith('application/problem+json', (string) $response->headers->get('Content-Type'));
        $problem = \json_decode($body, true);
        $this->assertIsArray($problem);
        $this->assertSame($type, $problem['type'] ?? null);
    }

    private function exportRows(): int
    {
        $count = $this->connection->fetchOne(
            'SELECT count(*) FROM audit_log WHERE action = :action',
            ['action' => ExportAuditTimeline::AUDIT_ACTION],
        );
        $this->assertIsNumeric($count);

        return (int) $count;
    }

    private function cleanUp(): void
    {
        $this->deleteSeededRows($this->connection);
        $this->connection->executeStatement(
            'DELETE FROM audit_log WHERE action = :action',
            ['action' => ExportAuditTimeline::AUDIT_ACTION],
        );
    }
}
