<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Shared\Event;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\DriverException;
use Erpify\Shared\Event\Domain\DomainEvent;
use Erpify\Shared\Event\Domain\OrganizationDomainEvent;
use Erpify\Shared\Uuid\Domain\Uuid;
use Erpify\Tests\Functional\ResolvesContainerServices;
use Erpify\Tests\Support\ApiSourceFiles;
use Erpify\Tests\Support\Database\OwnerConnection;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Test;
use ReflectionClass;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The log holds a closed list of the aggregates whose events belong to nobody: one of them names no organization, and
 * every other one says which. The list is compared with the code in both directions, so a kind of event nobody
 * classified is refused by the database and not filed under nobody, and one the code turned into an organization's
 * cannot go on being written without it.
 *
 * What a green does not prove is that a type is on the right side: that is the class it extends.
 *
 * @internal
 */
#[CoversNothing]
final class EventStoreOrganizationConstraintFunctionalTest extends KernelTestCase
{
    use ResolvesContainerServices;

    private const string CLOSED = 'event_store_organization_presence';

    #[Test]
    public function theListOfAggregatesOfNobodyIsTheOneOfTheCode(): void
    {
        $definition = OwnerConnection::beside($this->service(Connection::class))->fetchOne(
            "SELECT pg_get_constraintdef(oid) FROM pg_constraint WHERE conrelid = 'event_store'::regclass "
            . 'AND conname = ?',
            [self::CLOSED],
        );
        $this->assertIsString($definition);
        \preg_match_all("/'([^']+)'/", $definition, $listed);
        \sort($listed[1]);
        $ofNobody = $this->aggregateTypes(false);

        $this->assertContains('Iam.Identity', $ofNobody);
        $this->assertSame($ofNobody, $listed[1], 'A migration that replaces the constraint lists each aggregate whose '
            . 'events extend no OrganizationDomainEvent, and gives the rows of one that left the list their '
            . 'organization.');
        $this->assertSame([], \array_intersect($ofNobody, $this->aggregateTypes(true)), 'one aggregate, one side');
    }

    #[Test]
    public function anEventSaysWhichOrganizationExceptOneOfNobody(): void
    {
        $organized = $this->aggregateTypes(true);
        $this->assertContains('Backoffice.Bank', $organized);

        foreach ([...$organized, 'Nobody.Classified'] as $type) {
            $this->assertStringContainsString(self::CLOSED, $this->refusalOf($type, null), $type);
        }

        foreach ($this->aggregateTypes(false) as $type) {
            $this->assertSame('', $this->refusalOf($type, null), $type);
            $this->assertStringContainsString(self::CLOSED, $this->refusalOf($type, Uuid::generate()), $type);
        }
    }

    private function refusalOf(string $aggregateType, ?string $organizationId): string
    {
        $connection = OwnerConnection::openBeside($this->service(Connection::class));
        $connection->beginTransaction();

        try {
            $connection->executeStatement(
                'INSERT INTO event_store (event_id, aggregate_id, aggregate_type, aggregate_version, event_name, '
                . 'payload, metadata, tenant_id, occurred_on, recorded_on) '
                . "VALUES (gen_random_uuid(), gen_random_uuid(), ?, 1, 'probe.event', '{}', '{}', ?, now(), now())",
                [$aggregateType, $organizationId],
            );
        } catch (DriverException $driverException) {
            return $driverException->getMessage();
        } finally {
            $connection->rollBack();
            $connection->close();
        }

        return '';
    }

    /**
     * @return list<string> the aggregate types whose events carry an organization, or those whose events do not
     */
    private function aggregateTypes(bool $ofAnOrganization): array
    {
        $types = [];

        foreach (ApiSourceFiles::phpFiles() as $file) {
            $path = \substr($file->getPathname(), \strlen(ApiSourceFiles::root()) + 1, -4);
            $class = 'Erpify\\' . \str_replace('/', '\\', $path);

            if (
                \is_subclass_of($class, DomainEvent::class)
                && \is_subclass_of($class, OrganizationDomainEvent::class) === $ofAnOrganization
                && !(new ReflectionClass($class))->isAbstract()
            ) {
                $types[$class::aggregateType()] = true;
            }
        }

        \ksort($types);

        return \array_keys($types);
    }
}
