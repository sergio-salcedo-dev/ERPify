<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Shared\Event;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\DriverException;
use Erpify\Shared\Event\Domain\OrganizationDomainEvent;
use Erpify\Tests\Functional\ResolvesContainerServices;
use Erpify\Tests\Support\ApiSourceFiles;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Test;
use ReflectionClass;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The log refuses an event of an organization that does not say which, whoever writes it.
 *
 * The writer of this release always says. The previous image does not, and a row of its own stops every projection from
 * then on: they run inside the transaction of any event handled in process, and signing in publishes one.
 *
 * @internal
 */
#[CoversNothing]
final class EventStoreOrganizationConstraintFunctionalTest extends KernelTestCase
{
    use ResolvesContainerServices;

    #[Test]
    public function noAggregateWhoseEventsNameAnOrganizationMayLeaveItOut(): void
    {
        $types = $this->aggregateTypesOwnedByAnOrganization();
        $this->assertContains('Backoffice.Bank', $types);

        foreach ($types as $type) {
            $this->assertStringContainsString('_has_organization', $this->refusalOf($type), $type);
        }

        $this->assertSame('', $this->refusalOf('Iam.Identity'), 'an event of nobody is still written');
    }

    private function refusalOf(string $aggregateType): string
    {
        $connection = $this->service(Connection::class);
        $connection->beginTransaction();

        try {
            $connection->executeStatement(
                'INSERT INTO event_store (event_id, aggregate_id, aggregate_type, aggregate_version, event_name, '
                . 'payload, metadata, occurred_on, recorded_on) '
                . "VALUES (gen_random_uuid(), gen_random_uuid(), :type, 1, 'probe.event', '{}', '{}', now(), now())",
                ['type' => $aggregateType],
            );
        } catch (DriverException $driverException) {
            return $driverException->getMessage();
        } finally {
            $connection->rollBack();
        }

        return '';
    }

    /**
     * @return list<string>
     */
    private function aggregateTypesOwnedByAnOrganization(): array
    {
        $types = [];

        foreach (ApiSourceFiles::phpFiles() as $file) {
            $path = \substr($file->getPathname(), \strlen(ApiSourceFiles::root()) + 1, -4);
            $class = 'Erpify\\' . \str_replace('/', '\\', $path);

            if (
                \is_subclass_of($class, OrganizationDomainEvent::class)
                && !(new ReflectionClass($class))->isAbstract()
            ) {
                $types[$class::aggregateType()] = true;
            }
        }

        return \array_keys($types);
    }
}
