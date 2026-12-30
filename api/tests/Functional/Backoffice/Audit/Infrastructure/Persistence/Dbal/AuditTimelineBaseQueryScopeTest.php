<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Backoffice\Audit\Infrastructure\Persistence\Dbal;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Query\QueryBuilder;
use Erpify\Backoffice\Audit\Infrastructure\Persistence\Dbal\AuditTimelineKeysetPaginator;
use Erpify\Backoffice\Audit\Infrastructure\Persistence\Dbal\AuditTimelineKeysetSource;
use Erpify\Shared\Audit\Application\AuditLogEntry;
use Erpify\Shared\Audit\Domain\ActorContext;
use Erpify\Shared\Audit\Domain\AuditLevel;
use Erpify\Shared\Audit\Domain\AuditProvenance;
use Erpify\Shared\Audit\Infrastructure\Persistence\DbalAuditLogWriter;
use Erpify\Shared\Search\Domain\Exception\InvalidCursor;
use Erpify\Shared\Search\Domain\Exception\InvalidCursorCause;
use Erpify\Shared\Search\Domain\Page;
use Erpify\Shared\Search\Domain\SearchCriteria;
use Erpify\Shared\Search\Infrastructure\Persistence\Doctrine\SearchFieldMap;
use Erpify\Shared\Search\Infrastructure\Persistence\Doctrine\SortFieldMap;
use Erpify\Shared\Search\Infrastructure\Persistence\Keyset\Cursor;
use Erpify\Shared\Search\Infrastructure\Persistence\Keyset\CursorCodec;
use Erpify\Shared\Uuid\Domain\Uuid;
use Erpify\Tests\Double\Tenancy\FixedTenantContext;
use Erpify\Tests\Functional\SeatsAnOrganization;
use Erpify\Tests\Support\Database\OwnerConnection;
use Override;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use stdClass;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The audit timeline's cursor is bound to the base query its repository authored, the DBAL twin of
 * `KeysetBaseQueryScopeTest`. Without the base query in the fingerprint, two audit listings whose scopes live
 * in their base queries rather than in the request's filters would mint identical fingerprints, so a cursor
 * from one would be accepted on the other and walk it from a foreign boundary. Driven through the paginator the
 * container wires, against real Postgres, so the SQL text compared is the one DBAL renders for this platform.
 *
 * @internal
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 */
#[CoversClass(AuditTimelineKeysetSource::class)]
final class AuditTimelineBaseQueryScopeTest extends KernelTestCase
{
    use SeatsAnOrganization;

    private const int PAGE_LIMIT = 2;

    private Connection $connection;

    private AuditTimelineKeysetPaginator $paginator;

    #[Override]
    protected function setUp(): void
    {
        self::bootKernel();
        $this->enterOrganization();

        $connection = self::getContainer()->get(Connection::class);
        $this->assertInstanceOf(Connection::class, $connection);
        $this->connection = $connection;

        $paginator = self::getContainer()->get(AuditTimelineKeysetPaginator::class);
        $this->assertInstanceOf(AuditTimelineKeysetPaginator::class, $paginator);
        $this->paginator = $paginator;
    }

    #[Test]
    public function aCursorMintedOnOneBaseQueryIsRejectedOnAScopedOne(): void
    {
        $this->inRolledBackTransaction(function (): void {
            $this->seedTimeline();

            $page = $this->paginate($this->plainQuery());
            $this->assertNotNull($page->nextCursor, 'The seeded timeline must expose a next cursor.');

            try {
                $this->paginate($this->scopedQuery(AuditLevel::SECURITY), $page->nextCursor);
                $this->fail('A cursor minted on a different base query must be rejected.');
            } catch (InvalidCursor $invalidCursor) {
                // Rejected because the recomputed fingerprint no longer matches, not for an earlier reason.
                $this->assertSame(InvalidCursorCause::Fingerprint, $invalidCursor->cause);
            }
        });
    }

    /**
     * The release before the trail was scoped bound a cursor to everything but the organization. A page left open over
     * the deploy asks with one of those.
     */
    #[Test]
    public function aCursorThatNamesNoOrganizationIsRejected(): void
    {
        $this->inRolledBackTransaction(function (): void {
            $this->seedTimeline();
            $page = $this->paginate($this->plainQuery());
            $this->assertNotNull($page->nextCursor);

            $bound = [
                'table' => 'audit_log',
                'sort' => 'occurred_on',
                'direction' => 'DESC',
                'limit' => self::PAGE_LIMIT,
                'filters' => [],
                'baseQuery' => $this->plainQuery()->getSQL(),
            ];
            $codec = self::getContainer()->get(CursorCodec::class);
            $this->assertInstanceOf(CursorCodec::class, $codec);
            // Opening the current one with the same parts and the organization shows that nothing else differs.
            $current = $codec->decode(
                $page->nextCursor,
                $this->fingerprintOf(['organization' => FixedTenantContext::ORGANIZATION_ID] + $bound),
                Cursor::DIRECTION_AFTER,
            );
            $earlier = $codec->encode(
                new Cursor($current->version, $current->direction, $current->values, $this->fingerprintOf($bound)),
            );

            try {
                $this->paginate($this->plainQuery(), $earlier);
                $this->fail('A cursor that names no organization must be rejected.');
            } catch (InvalidCursor $invalidCursor) {
                $this->assertSame(InvalidCursorCause::Fingerprint, $invalidCursor->cause);
            }
        });
    }

    /** The base query of both is the same text. */
    #[Test]
    public function aCursorOfOneOrganizationIsRejectedByAnother(): void
    {
        $this->inRolledBackTransaction(function (): void {
            $this->seedTimeline();

            $page = $this->paginate($this->plainQuery());
            $this->assertNotNull($page->nextCursor);

            try {
                $this->paginate($this->plainQuery(), $page->nextCursor, FixedTenantContext::OTHER_ORGANIZATION_ID);
                $this->fail('A cursor minted for another organization must be rejected.');
            } catch (InvalidCursor $invalidCursor) {
                $this->assertSame(InvalidCursorCause::Fingerprint, $invalidCursor->cause);
            }
        });
    }

    #[Test]
    public function aCursorRoundTripsOnAnIdenticalBaseQueryBuiltForTheNextRequest(): void
    {
        $this->inRolledBackTransaction(function (): void {
            $this->seedTimeline();

            $first = $this->paginate($this->scopedQuery(AuditLevel::ACTIVITY));
            $this->assertNotNull($first->nextCursor);

            // A fresh builder, as the next HTTP request would make: the identity is the SQL, not the object.
            $second = $this->paginate($this->scopedQuery(AuditLevel::ACTIVITY), $first->nextCursor);

            $this->assertNotEmpty($second->items);
            $this->assertNotSame($this->ids($first), $this->ids($second));
        });
    }

    /**
     * The base query binds its SHAPE, never its bound values: the same scope over another value shares the
     * fingerprint. Binding values would turn an id in a route into part of the cursor's identity, which is the
     * request filters' job, and would make an array parameter's length shift it.
     */
    #[Test]
    public function theBaseQueryIsBoundByItsShapeNotItsBoundValues(): void
    {
        $this->inRolledBackTransaction(function (): void {
            $this->seedTimeline();

            $page = $this->paginate($this->scopedQuery(AuditLevel::ACTIVITY));
            $this->assertNotNull($page->nextCursor);

            $replayed = $this->paginate($this->scopedQuery(AuditLevel::SECURITY), $page->nextCursor);

            $this->assertNotEmpty($replayed->items, 'The replay must be accepted and walk the other value.');
        });
    }

    /**
     * @return Page<object>
     */
    private function paginate(
        QueryBuilder $baseQuery,
        ?string $cursor = null,
        string $organizationId = FixedTenantContext::ORGANIZATION_ID,
    ): Page {
        return $this->paginator->paginate(
            $this->connection,
            $baseQuery,
            'a',
            $organizationId,
            new SearchCriteria(cursor: $cursor, limit: self::PAGE_LIMIT),
            new SearchFieldMap([]),
            new SortFieldMap(['occurredOn' => 'a.occurred_on']),
            static function (array $row): object {
                $entry = new stdClass();
                $entry->id = $row['id'] ?? null;

                return $entry;
            },
        );
    }

    /**
     * @param array<string, mixed> $bound
     */
    private function fingerprintOf(array $bound): string
    {
        return \hash('xxh128', \json_encode($bound, JSON_THROW_ON_ERROR));
    }

    private function plainQuery(): QueryBuilder
    {
        return $this->connection->createQueryBuilder()->select('a.id', 'a.occurred_on')->from('audit_log', 'a');
    }

    private function scopedQuery(AuditLevel $level): QueryBuilder
    {
        return $this->plainQuery()->where('a.level = :scope')->setParameter('scope', $level->value);
    }

    private function seedTimeline(): void
    {
        OwnerConnection::beside($this->connection)->executeStatement('TRUNCATE audit_log RESTART IDENTITY');
        $writer = new DbalAuditLogWriter($this->connection);
        $base = new DateTimeImmutable('2026-03-01T12:00:00.000000+00:00');

        for ($i = 1; $i <= 6; ++$i) {
            foreach ([AuditLevel::ACTIVITY, AuditLevel::SECURITY] as $level) {
                $writer->write(AuditLogEntry::create(
                    \sprintf('SCOPE_PROBE_%02d', $i),
                    $level,
                    new AuditProvenance(ActorContext::anonymous(), Uuid::generate(), $base->modify("-{$i} minutes")),
                ));
            }
        }
    }

    /**
     * @param Page<object> $page
     *
     * @return list<mixed>
     */
    private function ids(Page $page): array
    {
        return \array_map(static fn (object $entry): mixed => $entry->id ?? null, $page->items);
    }

    /**
     * @param callable(): void $testBody
     */
    private function inRolledBackTransaction(callable $testBody): void
    {
        $this->connection->beginTransaction();

        try {
            $testBody();
        } finally {
            $this->connection->rollBack();
        }
    }
}
