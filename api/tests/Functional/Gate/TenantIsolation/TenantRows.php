<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Gate\TenantIsolation;

use Doctrine\DBAL\Connection;
use Erpify\Documents\Document\Domain\Storage\DocumentStorage;
use Erpify\Documents\Document\Domain\Storage\StorageArea;
use Erpify\Shared\Images\Domain\ImageId;
use Erpify\Shared\Images\Domain\Storage\ImageStorage;
use Erpify\Shared\Tenancy\Infrastructure\Registry\TenancyRegistry;
use Erpify\Tests\Double\Erasure\FakeErasureLedger;
use Erpify\Tests\Support\Database\OwnerConnection;
use Psr\Container\ContainerInterface;
use RuntimeException;

/**
 * Everything the two organizations hold outside an answer: every row of the tables that hold rows of somebody, the
 * documents' stored bytes and the scopes written to the erasure ledger.
 *
 * It reads and empties through {@see owner()}, the connection that has to see every organization's rows. Under a
 * role held to one organization a snapshot would come back empty, and nothing would be compared with nothing.
 *
 * @internal
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 */
final readonly class TenantRows
{
    /** Tables of these verdicts hold rows of an organization or of a person; the rest belong to the installation. */
    private const array ROWS_OF_SOMEBODY = ['tenant-owned', 'identity', 'shared-log'];

    public function __construct(private ContainerInterface $container)
    {
    }

    /**
     * @return list<string> `<table> <row as JSON>`
     */
    public function snapshot(SeededOrganization ...$organizations): array
    {
        $rows = \array_map(
            static fn (string $table): string => \sprintf(
                "SELECT '%1\$s ' || to_jsonb(held)::text AS held FROM %1\$s held",
                $table,
            ),
            ['organization', ...self::tables()],
        );
        $found = $this->owner()->fetchFirstColumn(\implode(' UNION ALL ', $rows) . ' ORDER BY held');

        return [...\array_map(self::text(...), $found), ...$this->outsideTheDatabase(...$organizations)];
    }

    /**
     * Every row of the tables a seed or a probe writes, and the bytes behind them.
     */
    public function empty(): void
    {
        foreach ($this->owner()->fetchFirstColumn('SELECT id FROM image') as $id) {
            $this->service(ImageStorage::class)->delete(ImageId::fromString(self::text($id)));
        }

        $scopes = 'SELECT scope_id FROM document UNION SELECT scope_id FROM upload_intent';

        foreach ($this->owner()->fetchFirstColumn($scopes) as $scope) {
            foreach (StorageArea::cases() as $area) {
                $this->service(DocumentStorage::class)->delete($area, self::text($scope));
            }
        }

        $this->owner()->executeStatement(\sprintf(
            'TRUNCATE %s CASCADE',
            \implode(', ', ['organization', ...self::tables()]),
        ));
        FakeErasureLedger::reset();
    }

    /**
     * The connection that sees every organization.
     */
    private function owner(): Connection
    {
        return OwnerConnection::beside($this->service(Connection::class));
    }

    /**
     * @return list<string>
     */
    private function outsideTheDatabase(SeededOrganization ...$organizations): array
    {
        $held = \array_map(
            static fn (string $scope): string => \sprintf('erasure_ledger {"scope_id": "%s"}', $scope),
            FakeErasureLedger::attempts(),
        );

        foreach ($organizations as $organization) {
            foreach ($organization->documentScopes() as $scope) {
                foreach (StorageArea::cases() as $area) {
                    if ($this->service(DocumentStorage::class)->has($area, $scope)) {
                        $held[] = \sprintf('document_storage {"area": "%s", "scope_id": "%s"}', $area->name, $scope);
                    }
                }
            }
        }

        return $held;
    }

    /**
     * @return list<string>
     */
    private static function tables(): array
    {
        $tables = [];

        foreach (TenancyRegistry::read(\dirname(__DIR__, 4) . '/.tenancy-table-policy') as $table => $declaration) {
            if (\in_array($declaration->verdict, self::ROWS_OF_SOMEBODY, true)) {
                $tables[] = $table;
            }
        }

        return $tables;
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

    private static function text(mixed $value): string
    {
        return \is_string($value) ? $value : throw new RuntimeException('Expected text from the database.');
    }
}
