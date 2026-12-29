<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Backoffice\Audit\Infrastructure\Controller;

use DateTimeImmutable;
use DateTimeZone;
use Doctrine\DBAL\Connection;
use Erpify\Backoffice\Audit\Application\AuditEventDetailFinder;
use Erpify\Backoffice\Audit\Domain\Exception\AuditEventNotFound;
use Erpify\Backoffice\Audit\Infrastructure\Controller\AuditEventDetailController;
use Erpify\Backoffice\Audit\Infrastructure\Http\AuditEventDetailResourceMapper;
use Erpify\Shared\Audit\Application\AuditLogEntry;
use Erpify\Shared\Audit\Domain\ActorContext;
use Erpify\Shared\Audit\Domain\AuditLevel;
use Erpify\Shared\Audit\Domain\AuditProvenance;
use Erpify\Shared\Audit\Domain\AuditResource;
use Erpify\Shared\Audit\Infrastructure\Persistence\DbalAuditLogWriter;
use Erpify\Shared\Uuid\Domain\Uuid;
use Erpify\Tests\Functional\AuthenticatesFunctionalRequests;
use Erpify\Tests\Support\Database\OwnerConnection;
use JsonException;
use Override;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Request;

/**
 * Proof-of-wire for the canonical audit-event detail (`GET /audit/events/{id}`) against REAL Postgres:
 * a `change` row's field-by-field diff round-trips through the DBAL by-id read, the mapper and the
 * resource responder, and the RFC 9457 pipeline distinguishes a malformed id (400 `invalid-uuid`,
 * guarded before any lookup) from a well-formed but absent one (404 `audit-event-not-found`).
 *
 * @internal
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 */
#[CoversClass(AuditEventDetailController::class)]
#[CoversClass(AuditEventDetailFinder::class)]
#[CoversClass(AuditEventNotFound::class)]
final class AuditEventDetailFunctionalTest extends WebTestCase
{
    use AuthenticatesFunctionalRequests;

    private const string ENDPOINT = '/api/v1/backoffice/audit/events';

    private const string ACTOR_ID = '11111111-1111-7111-8111-111111111111';

    private const string RESOURCE_ID = '22222222-2222-7222-8222-222222222222';

    private KernelBrowser $client;

    #[Override]
    protected function setUp(): void
    {
        $this->client = self::createClient();
        OwnerConnection::beside($this->connection())->executeStatement('TRUNCATE audit_log RESTART IDENTITY');
        $this->enterOrganization();

        $this->authenticateClient($this->client);
    }

    /**
     * @throws JsonException
     */
    public function testDetailReturnsTheFieldByFieldDiffOfAChangeRow(): void
    {
        $id = $this->seedChangeRow(['changes' => ['name' => ['old' => 'BBVA', 'new' => 'BBVA S.A.']]]);

        $data = $this->detail($id);

        $this->assertSame(
            [
                'id',
                'occurredOn',
                'level',
                'action',
                'actorType',
                'actorId',
                'correlationId',
                'resourceType',
                'resourceId',
                'actorErased',
                'resourceErased',
                'metadata',
            ],
            \array_keys($data),
        );
        $this->assertSame($id, $this->stringField($data, 'id'));
        $this->assertSame('change', $this->stringField($data, 'level'));
        $this->assertSame('BANK_UPDATED', $this->stringField($data, 'action'));
        $this->assertSame('Bank', $this->stringField($data, 'resourceType'));
        $this->assertArrayHasKey('actorErased', $data);
        $this->assertFalse($data['actorErased']);
        // Both axes travel: without this one the wire cannot tell an anonymisation pseudonym from a live
        // identifier, and every affordance built on `resourceId` treats it as one.
        $this->assertArrayHasKey('resourceErased', $data);
        $this->assertFalse($data['resourceErased']);
        $this->assertMicrosecondInstant('2026-03-02T10:11:12.123456+00:00', $data);

        // The diff travels under metadata.changes; JSONB drops key order, so assert the leaves.
        $change = $this->changeFor($data, 'name');
        $this->assertSame('BBVA', $change['old'] ?? null);
        $this->assertSame('BBVA S.A.', $change['new'] ?? null);
    }

    /**
     * @throws JsonException
     */
    public function testAMalformedIdIsRejectedAsFourHundredInvalidUuidBeforeAnyLookup(): void
    {
        $body = $this->get(self::ENDPOINT . '/not-a-uuid');

        self::assertResponseStatusCodeSame(400);
        $this->assertProblemJson();
        $this->assertSame('invalid-uuid', $this->type($body));
    }

    /**
     * @throws JsonException
     */
    public function testAWellFormedButAbsentIdIsFourHundredAndFour(): void
    {
        $body = $this->get(self::ENDPOINT . '/' . Uuid::generate());

        self::assertResponseStatusCodeSame(404);
        $this->assertProblemJson();
        $this->assertSame('audit-event-not-found', $this->type($body));
    }

    /**
     * @param array<string, mixed> $changes
     */
    private function seedChangeRow(array $changes): string
    {
        $entry = AuditLogEntry::create(
            'BANK_UPDATED',
            AuditLevel::CHANGE,
            new AuditProvenance(
                ActorContext::forUser(self::ACTOR_ID),
                Uuid::generate(),
                new DateTimeImmutable('2026-03-02T10:11:12.123456+00:00'),
            ),
            AuditResource::of('Bank', self::RESOURCE_ID),
            $changes,
        );
        (new DbalAuditLogWriter($this->connection()))->write($entry);

        return $entry->id;
    }

    /**
     * A `change` row `AuditLogEntry` refuses to build — a diff that is not a map of `{old, new}` pairs — seeded
     * by raw SQL, because that is the only road such a row ever took: it predates the metadata vocabulary, or
     * reached the table by another writer.
     *
     * @param array<string, mixed> $metadata
     *
     * @throws JsonException
     */
    private function seedUnbuildableChangeRow(array $metadata): string
    {
        $id = Uuid::generate();
        $this->connection()->executeStatement(
            'INSERT INTO audit_log (id, level, action, actor_type, actor_id, correlation_id, resource_type, '
            . 'resource_id, metadata, occurred_on) '
            . "VALUES (CAST(:id AS UUID), 'change', 'BANK_UPDATED', 'user', CAST(:actorId AS UUID), "
            . "CAST(:correlationId AS UUID), 'Bank', CAST(:resourceId AS UUID), CAST(:metadata AS JSONB), NOW())",
            [
                'id' => $id,
                'actorId' => self::ACTOR_ID,
                'correlationId' => Uuid::generate(),
                'resourceId' => self::RESOURCE_ID,
                'metadata' => \json_encode($metadata, JSON_THROW_ON_ERROR),
            ],
        );

        return $id;
    }

    /**
     * @throws JsonException
     *
     * @return array<string, mixed>
     */
    private function detail(string $id): array
    {
        $body = $this->get(self::ENDPOINT . '/' . $id);

        self::assertResponseIsSuccessful();
        $this->assertArrayHasKey('data', $body);
        $this->assertIsArray($body['data']);

        /** @phpstan-var array<string, mixed> */
        return $body['data'];
    }

    /**
     * @param array<string, mixed> $data
     */
    private function assertMicrosecondInstant(string $expectedUtc, array $data): void
    {
        $this->assertArrayHasKey('occurredOn', $data);
        $this->assertIsString($data['occurredOn']);

        $this->assertSame(
            $expectedUtc,
            (new DateTimeImmutable($data['occurredOn']))
                ->setTimezone(new DateTimeZone('UTC'))
                ->format('Y-m-d\TH:i:s.uP'),
        );
    }

    /**
     * `metadata` is a MAP on the wire, and an entry carrying none must still say so. This asserts the
     * response BYTES rather than the decoded body, because `json_decode` cannot tell the two apart —
     * `{}` and `[]` both arrive as a PHP `[]` — which is exactly how the client's guard came to reject
     * a shape every green assertion here called an array. That guard admits an object and refuses an
     * array, so `[]` blanks the investigation drawer with no visible error.
     */
    public function testAnEntryWithNoMetadataSerializesItAsAnObject(): void
    {
        $id = $this->seedChangeRow([]);

        $this->detail($id);
        $content = (string) $this->client->getResponse()->getContent();

        $this->assertStringContainsString('"metadata":{}', $content);
        $this->assertStringNotContainsString('"metadata":[]', $content);
    }

    /**
     * A `change` row whose diff came out empty — every field discarded by the diff builder, or a write that
     * touched only a to-many collection — is kept as evidence, and must still reach the wire as a MAP. The
     * writer seals only the top level of `metadata`, so such a row — this seed and the capture listener's
     * alike — is stored as `"changes":[]`, and `json_decode(…, true)` would hand it back as a PHP `[]` even
     * had it been stored as `{}`. Without the mapper's seal it is served as `"changes":[]`, which the
     * client's guard refuses and with it the whole detail envelope. Asserted over the BYTES for the reason
     * the test above gives.
     */
    public function testAnEmptyDiffSerializesChangesAsAnObject(): void
    {
        $id = $this->seedChangeRow(['changes' => [], 'operation' => 'UPDATED']);

        $this->detail($id);
        $content = (string) $this->client->getResponse()->getContent();

        $this->assertStringContainsString('"changes":{}', $content);
        $this->assertStringNotContainsString('"changes":[]', $content);
        $this->assertStringContainsString('"operation":"UPDATED"', $content);
    }

    /**
     * A `changes` that is not a map was never sealed per field, so its content is withheld while its shape
     * reaches the wire: `null` as `null`, a scalar as a scalar, a list as a list of the same length. The
     * client keys its degradation on the shape alone; the reasoning lives in the audit ADR (D4, `changes` on
     * the wire). Asserted over the DECODED body and over the raw bytes, so the stored value is proven absent
     * rather than merely replaced at one key.
     *
     * @throws JsonException
     */
    #[DataProvider('provideANonMapChangesKeepsItsShapeAndLosesItsContentCases')]
    public function testANonMapChangesKeepsItsShapeAndLosesItsContent(mixed $changes, mixed $served): void
    {
        $id = $this->seedUnbuildableChangeRow(['changes' => $changes, 'operation' => 'UPDATED']);

        $data = $this->detail($id);

        self::assertResponseStatusCodeSame(200);
        $this->assertArrayHasKey('metadata', $data);
        $this->assertIsArray($data['metadata']);
        $this->assertArrayHasKey('changes', $data['metadata']);
        $this->assertSame($served, $data['metadata']['changes']);
        $this->assertStringNotContainsString('jane.doe', (string) $this->client->getResponse()->getContent());
    }

    /**
     * @return iterable<string, array{mixed, mixed}>
     */
    public static function provideANonMapChangesKeepsItsShapeAndLosesItsContentCases(): iterable
    {
        $withheld = AuditEventDetailResourceMapper::WITHHELD;

        yield 'null' => [null, null];
        yield 'string' => ['jane.doe@example.test', $withheld];
        yield 'empty string' => ['', $withheld];
        yield 'int' => [7, $withheld];
        yield 'zero' => [0, $withheld];
        yield 'float' => [1.5, $withheld];
        yield 'true' => [true, $withheld];
        yield 'false' => [false, $withheld];
        yield 'list' => [[['old' => 'jane.doe@example.test', 'new' => 'x'], 'jane.doe'], [$withheld, $withheld]];
    }

    /**
     * A map has the shape of a sealed diff whether or not anything sealed it, so on a row that is not `change`
     * — the one level only the change-capture listener mints — it is withheld whole, keys included, however
     * exactly it imitates a diff. Seeded by raw SQL because `AuditLogEntry` refuses to build such an entry,
     * which is the population this read-side rule exists for: rows that reached the table by another road.
     *
     * @throws JsonException
     */
    public function testADiffShapedMapOnARowThatIsNotAChangeRowIsWithheldWhole(): void
    {
        $id = Uuid::generate();
        $this->connection()->executeStatement(
            'INSERT INTO audit_log (id, level, action, actor_type, actor_id, correlation_id, metadata, occurred_on) '
            . "VALUES (CAST(:id AS UUID), 'activity', 'BANK_UPDATED', 'user', CAST(:actorId AS UUID), "
            . 'CAST(:correlationId AS UUID), CAST(:metadata AS JSONB), NOW())',
            [
                'id' => $id,
                'actorId' => self::ACTOR_ID,
                'correlationId' => Uuid::generate(),
                'metadata' => \json_encode(
                    ['changes' => ['jane.doe@example.test' => ['old' => 'jane.doe@example.test', 'new' => 'x']]],
                    JSON_THROW_ON_ERROR,
                ),
            ],
        );

        $data = $this->detail($id);

        $this->assertArrayHasKey('metadata', $data);
        $this->assertIsArray($data['metadata']);
        $this->assertSame(AuditEventDetailResourceMapper::WITHHELD, $data['metadata']['changes'] ?? null);
        $this->assertStringNotContainsString('jane.doe', (string) $this->client->getResponse()->getContent());
    }

    /**
     * @param array<string, mixed> $data
     *
     * @return array<string, mixed>
     */
    private function changeFor(array $data, string $field): array
    {
        $this->assertArrayHasKey('metadata', $data);
        $this->assertIsArray($data['metadata']);
        $changes = $data['metadata']['changes'] ?? null;
        $this->assertIsArray($changes);
        $change = $changes[$field] ?? null;
        $this->assertIsArray($change);

        /** @phpstan-var array<string, mixed> */
        return $change;
    }

    private function assertProblemJson(): void
    {
        $contentType = $this->client->getResponse()->headers->get('Content-Type');
        $this->assertIsString($contentType);
        $this->assertStringContainsString('application/problem+json', $contentType);
    }

    /**
     * @param array<string, mixed> $data
     */
    private function stringField(array $data, string $key): string
    {
        $this->assertArrayHasKey($key, $data);
        $this->assertIsString($data[$key]);

        return $data[$key];
    }

    /**
     * @param array<string, mixed> $body
     */
    private function type(array $body): string
    {
        $this->assertArrayHasKey('type', $body);
        $this->assertIsString($body['type']);

        return $body['type'];
    }

    /**
     * @throws JsonException
     *
     * @return array<string, mixed>
     */
    private function get(string $url): array
    {
        $this->client->request(Request::METHOD_GET, $url);

        $decoded = \json_decode((string) $this->client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
        $this->assertIsArray($decoded);

        /** @phpstan-var array<string, mixed> */
        return $decoded;
    }

    private function connection(): Connection
    {
        $connection = self::getContainer()->get(Connection::class);
        $this->assertInstanceOf(Connection::class, $connection);

        return $connection;
    }
}
