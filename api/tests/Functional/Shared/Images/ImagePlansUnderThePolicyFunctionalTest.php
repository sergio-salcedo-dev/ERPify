<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Shared\Images;

use Closure;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Logging\Middleware;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\EntityManagerInterface;
use Erpify\Shared\Images\Domain\DerivativeOrigin;
use Erpify\Shared\Images\Domain\ImageId;
use Erpify\Shared\Images\Domain\OwnedOrigin;
use Erpify\Shared\Images\Infrastructure\Persistence\Doctrine\DbalImagesOfEveryOrganization;
use Erpify\Shared\Images\Infrastructure\Persistence\Doctrine\DoctrineImageRepository;
use Erpify\Shared\Tenancy\Infrastructure\Dbal\RowSecurityMiddleware;
use Erpify\Shared\Uuid\Domain\Uuid;
use Erpify\Tests\Double\Tenancy\FixedTenantContext;
use Erpify\Tests\Functional\ResolvesContainerServices;
use Erpify\Tests\Functional\SeatsAnOrganization;
use Erpify\Tests\Support\Database\OwnerConnection;
use Override;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\ErrorHandler\BufferingLogger;

/**
 * The plan of each statement over the images, as the role that sends it in production and over the images of two
 * organizations and of people: the policy is part of the statement, so a plan taken as the owner says nothing of it.
 *
 * @internal
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 */
#[CoversClass(DbalImagesOfEveryOrganization::class)]
#[CoversClass(DoctrineImageRepository::class)]
final class ImagePlansUnderThePolicyFunctionalTest extends KernelTestCase
{
    use ResolvesContainerServices;
    use SeatsAnOrganization;

    private const string TYPE = 'Documents.Document';

    private const int DOCUMENTS_EACH = 2_000;

    private const int PAGES = 5;

    private BufferingLogger $sent;

    private Connection $connection;

    #[Override]
    protected function setUp(): void
    {
        self::bootKernel();
        $this->sent = new BufferingLogger();
        $this->seatOrganization(FixedTenantContext::OTHER_ORGANIZATION_ID);
        $this->enterOrganization();
        $this->connection = $this->service(Connection::class);
        OwnerConnection::compact($this->connection, 'image');
    }

    protected function tearDown(): void
    {
        if ($this->connection->isTransactionActive()) {
            $this->connection->rollBack();
            $this->connection->close();
        }

        // The logger prints whatever it still holds.
        $this->sent->cleanLogs();
        parent::tearDown();
    }

    /**
     * @param Closure(DoctrineImageRepository, ImageId, DerivativeOrigin): mixed $read
     */
    #[Test]
    #[DataProvider('provideAReadOfTheApplicationUsesAnIndexCases')]
    public function aReadOfTheApplicationUsesAnIndex(Closure $read, string $index): void
    {
        $this->openAs($this->service(Connection::class), new RowSecurityMiddleware($this->rowSecurity()));
        [$imageId, $origin] = $this->seed();
        $repository = new DoctrineImageRepository(
            new EntityManager($this->connection, $this->service(EntityManagerInterface::class)->getConfiguration()),
            $this->rowSecurity(),
        );
        $this->sent->cleanLogs();

        $read($repository, $imageId, $origin);

        $this->assertStringContainsString(\sprintf('"Index Name": "%s"', $index), $this->planOfTheLastRead());
    }

    /**
     * @return iterable<string, array{Closure(DoctrineImageRepository, ImageId, DerivativeOrigin): mixed, string}>
     */
    public static function provideAReadOfTheApplicationUsesAnIndexCases(): iterable
    {
        $organizationId = FixedTenantContext::ORGANIZATION_ID;

        yield 'an image of the organization' => [
            static fn (DoctrineImageRepository $images, ImageId $id): mixed => $images->find($organizationId, $id),
            'image_pkey',
        ];
        yield 'an image of nobody' => [
            static fn (DoctrineImageRepository $images, ImageId $id): mixed => $images->findOfNobody($id),
            'image_pkey',
        ];
        yield 'a page of a document' => [
            static fn (DoctrineImageRepository $images, ImageId $id, DerivativeOrigin $origin): mixed => $images
                ->findByOriginPart($organizationId, $origin, 1),
            'idx_image_organization_origin',
        ];
        yield 'everything that derives from a document' => [
            static fn (DoctrineImageRepository $images, ImageId $id, DerivativeOrigin $origin): mixed => $images
                ->idsByOrigin($organizationId, $origin, 25),
            'idx_image_organization_origin',
        ];
    }

    /**
     * @param Closure(DbalImagesOfEveryOrganization, ImageId): mixed $read
     */
    #[Test]
    #[DataProvider('provideAReadOfEveryOrganizationUsesAnIndexCases')]
    public function aReadOfEveryOrganizationUsesAnIndex(Closure $read, string $index): void
    {
        $sweep = self::getContainer()->get('doctrine.dbal.sweep_connection');
        $this->assertInstanceOf(Connection::class, $sweep);
        $this->openAs($sweep);
        [$imageId] = $this->seed();
        $this->sent->cleanLogs();

        $read(new DbalImagesOfEveryOrganization($this->connection), $imageId);

        $this->assertStringContainsString(\sprintf('"Index Name": "%s"', $index), $this->planOfTheLastRead());
    }

    /**
     * @return iterable<string, array{Closure(DbalImagesOfEveryOrganization, ImageId): mixed, string}>
     */
    public static function provideAReadOfEveryOrganizationUsesAnIndexCases(): iterable
    {
        yield 'whose an image is' => [
            static fn (DbalImagesOfEveryOrganization $images, ImageId $id): mixed => $images
                ->belongsToAnotherThan(FixedTenantContext::OTHER_ORGANIZATION_ID, $id),
            'image_pkey',
        ];
        yield 'a page of the documents that have derivatives' => [
            static fn (DbalImagesOfEveryOrganization $images): mixed => $images->originsOfType(
                self::TYPE,
                25,
                new OwnedOrigin(FixedTenantContext::ORGANIZATION_ID, '80000000-0000-4000-8000-000000000000'),
            ),
            'idx_image_origin',
        ];
    }

    private function openAs(Connection $role, RowSecurityMiddleware ...$middlewares): void
    {
        $this->connection = DriverManager::getConnection(
            $role->getParams(),
            (clone $role->getConfiguration())->setMiddlewares([...$middlewares, new Middleware($this->sent)]),
        );
        $this->connection->beginTransaction();
    }

    /**
     * @return array{ImageId, DerivativeOrigin} an image of the organization in context, and its document
     */
    private function seed(): array
    {
        $rowSecurity = $this->rowSecurity();

        foreach ([FixedTenantContext::OTHER_ORGANIZATION_ID, FixedTenantContext::ORGANIZATION_ID] as $organizationId) {
            $rowSecurity->actingFor($organizationId, fn () => $this->insert($organizationId));
        }

        $rowSecurity->actingForNobody(fn () => $this->insert(null));
        OwnerConnection::letAnalyze($this->connection, 'image');

        /** @var array{id: string, origin_id: string} $row */
        $row = $this->connection->fetchAssociative(
            'SELECT id, origin_id FROM image WHERE organization_id = ? AND origin_part = 1 LIMIT 1',
            [FixedTenantContext::ORGANIZATION_ID],
        );
        $this->assertTrue(Uuid::isValid($row['id']));

        return [ImageId::fromString($row['id']), new DerivativeOrigin(self::TYPE, $row['origin_id'])];
    }

    private function insert(?string $organizationId): void
    {
        $this->connection->executeStatement(
            'INSERT INTO image (id, organization_id, digest, media_type, width, height, byte_size, origin_type, '
            . 'origin_id, origin_part, created_at) '
            . "SELECT gen_random_uuid(), CAST(:organization AS UUID), repeat('0', 64), "
            . "'image/webp', 1, 1, 1, CAST(:type AS VARCHAR), "
            . 'CASE WHEN CAST(:type AS VARCHAR) IS NULL THEN NULL ELSE d.id END, '
            . 'CASE WHEN CAST(:type AS VARCHAR) IS NULL THEN NULL ELSE p.part END, NOW() '
            . 'FROM (SELECT gen_random_uuid() AS id FROM generate_series(1, CAST(:documents AS INT))) d '
            . 'CROSS JOIN generate_series(1, CAST(:pages AS INT)) AS p(part)',
            [
                'organization' => $organizationId,
                'type' => null === $organizationId ? null : self::TYPE,
                'documents' => self::DOCUMENTS_EACH,
                'pages' => self::PAGES,
            ],
        );
    }

    private function planOfTheLastRead(): string
    {
        /** @var list<array{string, string, array{sql?: string, params?: array<int, mixed>}}> $statements */
        $statements = $this->sent->cleanLogs();

        foreach (\array_reverse($statements) as [, , $context]) {
            $sql = $context['sql'] ?? '';

            if (1 === \preg_match('/^SELECT .*\bFROM image\b/s', $sql)) {
                $plan = $this->connection->fetchOne(
                    'EXPLAIN (FORMAT JSON) ' . $sql,
                    \array_values($context['params'] ?? []),
                );
                $this->assertIsString($plan);
                $this->assertStringNotContainsString('"Node Type": "Seq Scan"', $plan);

                return $plan;
            }
        }

        $this->fail('Nothing read the images.');
    }
}
