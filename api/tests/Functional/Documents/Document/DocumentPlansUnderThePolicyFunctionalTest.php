<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Documents\Document;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Logging\Middleware;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\EntityManagerInterface;
use Erpify\Documents\Document\Domain\DocumentState;
use Erpify\Documents\Document\Domain\Upload\UploadIntentState;
use Erpify\Documents\Document\Infrastructure\Persistence\Doctrine\DbalDocumentScanBacklog;
use Erpify\Documents\Document\Infrastructure\Persistence\Doctrine\DbalDocumentSeriesRepository;
use Erpify\Documents\Document\Infrastructure\Persistence\Doctrine\DoctrineDocumentCustodyRepository;
use Erpify\Documents\Document\Infrastructure\Persistence\Doctrine\DoctrineDocumentListingRepository;
use Erpify\Documents\Document\Infrastructure\Persistence\Doctrine\DoctrineUploadIntentRepository;
use Erpify\Shared\Search\Domain\SearchCriteria;
use Erpify\Shared\Search\Infrastructure\Persistence\Doctrine\DoctrineSearchEngine;
use Erpify\Shared\Tenancy\Infrastructure\Dbal\EachOrganization;
use Erpify\Shared\Tenancy\Infrastructure\Dbal\RowSecurityMiddleware;
use Erpify\Shared\Tenancy\Infrastructure\Dbal\RowSecurityOrganization;
use Erpify\Shared\Tenancy\Infrastructure\ScopedTenantContext;
use Erpify\Shared\Uuid\Domain\Uuid;
use Erpify\Tests\Functional\SeatsAnOrganization;
use Erpify\Tests\Support\Database\OwnerConnection;
use Override;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\ErrorHandler\BufferingLogger;

/**
 * The plans of the Documents queries as the role production uses, over the documents of two organizations: the policy
 * is part of each statement, so a plan taken as the owner says nothing about it.
 *
 * @internal
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 */
#[CoversClass(DbalDocumentScanBacklog::class)]
#[CoversClass(DbalDocumentSeriesRepository::class)]
#[CoversClass(DoctrineDocumentCustodyRepository::class)]
#[CoversClass(DoctrineDocumentListingRepository::class)]
#[CoversClass(DoctrineUploadIntentRepository::class)]
final class DocumentPlansUnderThePolicyFunctionalTest extends KernelTestCase
{
    use PlantsNamedDocuments;
    use SeatsAnOrganization;

    private const int DOCUMENTS_EACH = 10_000;

    private const int TRAIL_LENGTH = 200;

    private const array TABLES = ['document', 'document_series', 'document_custody', 'upload_intent'];

    private BufferingLogger $sent;

    private Connection $logged;

    #[Override]
    protected function setUp(): void
    {
        self::bootKernel();
        $this->sent = new BufferingLogger();
        $application = $this->application();
        OwnerConnection::compact($application, ...self::TABLES);
        $this->logged = DriverManager::getConnection(
            $application->getParams(),
            (clone $application->getConfiguration())->setMiddlewares([
                new RowSecurityMiddleware($this->service(RowSecurityOrganization::class)),
                new Middleware($this->sent),
            ]),
        );
        $this->logged->beginTransaction();
    }

    protected function tearDown(): void
    {
        $this->logged->rollBack();
        $this->logged->close();
        // The logger prints whatever it still holds.
        $this->sent->cleanLogs();
        parent::tearDown();
    }

    /**
     * @param callable(self, string, string): mixed $read receives the organization and one of its documents
     */
    #[Test]
    #[DataProvider('provideAReadUsesAnIndexUnderThePolicyCases')]
    public function aReadUsesAnIndexUnderThePolicy(
        callable $read,
        string $condition,
        string $index,
        ?string $inOrderUnder,
    ): void {
        $mine = Uuid::generate();
        $this->seed(Uuid::generate());
        $documentId = $this->seed($mine);

        foreach (self::TABLES as $table) {
            OwnerConnection::letAnalyze($this->logged, $table);
        }

        $this->assertSame(self::DOCUMENTS_EACH, $this->logged->fetchOne('SELECT COUNT(*) FROM document'));
        $this->sent->cleanLogs();
        $read($this, $mine, $documentId);
        $plan = $this->planOfTheLastStatementOver($condition);

        $this->assertNotSame(
            0,
            $this->logged->fetchOne("SELECT reltuples FROM pg_class WHERE oid = 'document'::regclass"),
        );
        $this->assertStringContainsString(\sprintf('"Index Name": "%s"', $index), $plan);
        $this->assertStringContainsString('"Subplan Name": "InitPlan', $plan, 'the policy asks the setting once');
        $this->assertStringNotContainsString('"Node Type": "Seq Scan"', $plan);

        if (null !== $inOrderUnder) {
            $this->assertStringContainsString(
                \sprintf('"Index Cond": "(%s = ', $inOrderUnder),
                \str_replace('((', '(', $plan),
            );
            $this->assertStringNotContainsString('"Node Type": "Sort"', $plan);
        }
    }

    /**
     * @return iterable<string, array{callable(self, string, string): mixed, string, string, ?string}>
     */
    public static function provideAReadUsesAnIndexUnderThePolicyCases(): iterable
    {
        yield 'a page of the list, in order' => [
            static fn (self $test, string $organizationId): mixed => (new DoctrineDocumentListingRepository(
                new EntityManager($test->logged, $test->service(EntityManagerInterface::class)->getConfiguration()),
                $test->service(DoctrineSearchEngine::class),
            ))->search($organizationId, new SearchCriteria(limit: 25)),
            'created_at',
            'idx_document_organization_created_at_id',
            'organization_id',
        ];
        yield 'the versions of a series' => [
            static fn (self $test, string $organization, string $id): mixed => (new DbalDocumentSeriesRepository(
                $test->logged,
            ))->versionsOf($organization, $id, null, 25),
            'series_id',
            'idx_document_organization_series',
            null,
        ];
        yield 'a custody trail' => [
            static fn (self $test, string $organization, string $id): mixed => (new DoctrineDocumentCustodyRepository(
                new EntityManager($test->logged, $test->service(EntityManagerInterface::class)->getConfiguration()),
                $test->logged,
                $test->service(EachOrganization::class),
            ))->trailAfter($organization, $id, 0, 25),
            'document_id',
            'uniq_document_custody_document_seq',
            'document_id',
        ];
        yield 'the upload a retry names' => [
            static fn (self $test, string $organizationId): mixed => (new DoctrineUploadIntentRepository(
                new EntityManager($test->logged, $test->service(EntityManagerInterface::class)->getConfiguration()),
                $test->logged,
                $test->service(EachOrganization::class),
            ))->findByKeyHash($organizationId, \hash('sha256', '7')),
            'key_hash = ',
            'uniq_upload_intent_organization_key_hash',
            null,
        ];
    }

    #[Test]
    public function theTurnsOfTheDueScansAreReadFromTheIndexOfEachOrganization(): void
    {
        $sweep = self::getContainer()->get('doctrine.dbal.sweep_connection');
        $this->assertInstanceOf(Connection::class, $sweep);
        $queue = DriverManager::getConnection(
            $sweep->getParams(),
            (clone $sweep->getConfiguration())->setMiddlewares([new Middleware($this->sent)]),
        );
        $queue->beginTransaction();

        try {
            $this->seed(Uuid::generate(), $queue);
            $this->seed(Uuid::generate(), $queue);
            OwnerConnection::letAnalyze($queue, 'organization');
            OwnerConnection::letAnalyze($queue, 'document');
            $this->sent->cleanLogs();

            $this->assertCount(10, (new DbalDocumentScanBacklog($queue))->dueCandidates(10));

            $plan = $this->planOfTheLastStatementOver('next_scan_at', $queue);
        } finally {
            $queue->rollBack();
            $queue->close();
        }

        $this->assertStringContainsString('"Index Name": "idx_document_organization_scan_due"', $plan);
        $this->assertDoesNotMatchRegularExpression('/"Seq Scan"[^}]*"Relation Name": "document"/', $plan);
    }

    /**
     * @return string the id of one document that is the first of its series
     */
    private function seed(string $organizationId, ?Connection $connection = null): string
    {
        $connection ??= $this->logged;
        $connection->executeStatement(
            "INSERT INTO organization (id, name, created_at, updated_at) VALUES (?, 'Plan', NOW(), NOW())",
            [$organizationId],
        );
        $this->service(ScopedTenantContext::class)->enter($organizationId);
        $count = ['organization' => $organizationId, 'count' => self::DOCUMENTS_EACH];
        $connection->executeStatement(
            'INSERT INTO document_series (id, organization_id, created_at) '
            . 'SELECT gen_random_uuid(), CAST(:organization AS UUID), NOW() FROM generate_series(1, '
            . 'CAST(:count AS INT))',
            $count,
        );
        $connection->executeStatement(
            'INSERT INTO document (id, organization_id, scope_id, series_id, uploader_id, state, digest, size_bytes, '
            . 'next_scan_at, promoted_at, created_at, updated_at) '
            . 'SELECT s.id, s.organization_id, gen_random_uuid(), s.id, gen_random_uuid(), '
            . "CASE WHEN random() < 0.05 THEN :received ELSE :ready END, repeat('0', 64), 1, "
            . "NOW() - random() * INTERVAL '1 day', NOW(), NOW() - random() * INTERVAL '365 days', NOW() "
            . 'FROM document_series s WHERE s.organization_id = CAST(:organization AS UUID)',
            [
                'organization' => $organizationId,
                'received' => DocumentState::Received->value,
                'ready' => DocumentState::Ready->value,
            ],
        );
        $connection->executeStatement(
            'INSERT INTO document_custody (id, organization_id, document_id, seq, event, created_at) '
            . "SELECT gen_random_uuid(), organization_id, id, 1, 'received', NOW() FROM document "
            . 'WHERE organization_id = CAST(:organization AS UUID)',
            ['organization' => $organizationId],
        );
        $connection->executeStatement(
            'INSERT INTO upload_intent (id, organization_id, actor_id, scope_id, state, declared_size, key_hash, '
            . 'retention_reason, legal_basis, created_at, ttl_expires_at) '
            . 'SELECT gen_random_uuid(), CAST(:organization AS UUID), gen_random_uuid(), gen_random_uuid(), :state, 1, '
            . "encode(sha256(convert_to(CAST(g AS TEXT), 'UTF8')), 'hex'), 'technical-file', 'contract', NOW(), "
            . "NOW() + INTERVAL '1 day' FROM generate_series(1, CAST(:count AS INT)) g",
            $count + ['state' => UploadIntentState::Declared->value],
        );
        $id = $connection->fetchOne(
            'SELECT id FROM document WHERE organization_id = CAST(:organization AS UUID) LIMIT 1',
            ['organization' => $organizationId],
        );
        $this->assertIsString($id);
        // One document has a trail longer than a page, which is what makes reading it in order worth an index.
        $connection->executeStatement(
            'INSERT INTO document_custody (id, organization_id, document_id, seq, event, created_at) '
            . 'SELECT gen_random_uuid(), CAST(:organization AS UUID), CAST(:document AS UUID), g, :event, NOW() '
            . 'FROM generate_series(2, CAST(:length AS INT)) g',
            [
                'organization' => $organizationId,
                'document' => $id,
                'event' => 'rescan_requested',
                'length' => self::TRAIL_LENGTH,
            ],
        );

        return $id;
    }

    private function planOfTheLastStatementOver(string $condition, ?Connection $connection = null): string
    {
        /** @var list<array{string, string, array{sql?: string, params?: array<int, mixed>}}> $statements */
        $statements = $this->sent->cleanLogs();

        foreach (\array_reverse($statements) as [, , $context]) {
            $sql = $context['sql'] ?? '';

            if (\str_starts_with($sql, 'SELECT') && \str_contains($sql, $condition)) {
                $plan = ($connection ?? $this->logged)->fetchOne(
                    'EXPLAIN (FORMAT JSON) ' . $sql,
                    \array_values($context['params'] ?? []),
                );
                $this->assertIsString($plan);

                return $plan;
            }
        }

        $this->fail('The repository read nothing.');
    }
}
