<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Shared\Audit;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\DriverException;
use Erpify\Shared\Audit\Application\AuditLogEntry;
use Erpify\Shared\Audit\Application\AuditLogWriter;
use Erpify\Shared\Audit\Domain\ActorContext;
use Erpify\Shared\Audit\Domain\AuditLevel;
use Erpify\Shared\Audit\Domain\AuditProvenance;
use Erpify\Shared\Audit\Infrastructure\Persistence\DbalAuditLogWriter;
use Erpify\Shared\Uuid\Domain\Uuid;
use Erpify\Tests\Double\Tenancy\FixedTenantContext;
use Erpify\Tests\Functional\ResolvesContainerServices;
use Erpify\Tests\Functional\SeatsAnOrganization;
use Override;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Whose row an audit row is: the organization the work acts for, or nobody's, and never one a writer chooses.
 *
 * @internal
 */
#[CoversClass(DbalAuditLogWriter::class)]
final class AuditRowOrganizationFunctionalTest extends KernelTestCase
{
    use PlantsAuditRowsOfEveryone;
    use ResolvesContainerServices;
    use SeatsAnOrganization;

    private Connection $connection;

    #[Override]
    protected function setUp(): void
    {
        self::bootKernel();
        $this->connection = $this->service(Connection::class);
    }

    protected function tearDown(): void
    {
        $this->removeThePlanted();
        parent::tearDown();
    }

    #[DataProvider('provideTheRowIsOfWhoeverTheWorkActsForCases')]
    #[Test]
    public function theRowIsOfWhoeverTheWorkActsFor(?string $organizationId): void
    {
        if (null !== $organizationId) {
            $this->enterOrganization($organizationId);
        }

        $entry = AuditLogEntry::create('LOGIN_REFUSED', AuditLevel::SECURITY, new AuditProvenance(
            ActorContext::anonymous(),
            Uuid::generate(),
            new DateTimeImmutable('2026-07-01T10:00:00+00:00'),
        ));
        $this->planted[] = $entry->id;

        $this->service(AuditLogWriter::class)->write($entry);

        $this->assertSame(
            ['written' => $organizationId],
            $this->columnOf(['written' => $entry->id], 'organization_id'),
        );
        $this->assertSame(
            null === $organizationId ? [] : [$entry->id],
            $this->connection->fetchFirstColumn('SELECT id FROM audit_log WHERE id = ?', [$entry->id]),
            'the writer of a row of nobody does not read it back',
        );
    }

    /**
     * @return iterable<string, array{string|null}>
     */
    public static function provideTheRowIsOfWhoeverTheWorkActsForCases(): iterable
    {
        yield 'a session' => [FixedTenantContext::ORGANIZATION_ID];
        yield 'a failed sign-in, a schedule or a command' => [null];
    }

    /** Neither for another organization, nor for nobody while acting for one: the row would leave its own trail. */
    #[DataProvider('provideTheDatabaseRefusesARowOfSomebodyElseCases')]
    #[Test]
    public function theDatabaseRefusesARowOfSomebodyElse(?string $actsFor, ?string $written): void
    {
        if (null !== $actsFor) {
            $this->enterOrganization($actsFor);
        }

        try {
            $this->connection->executeStatement(
                'INSERT INTO audit_log (id, organization_id, level, action, actor_type, correlation_id, metadata, '
                . "occurred_on) VALUES (gen_random_uuid(), ?, 'security', 'FORGED', 'system', gen_random_uuid(), "
                . "'{}', now())",
                [$written],
            );
            $this->fail('The database took it.');
        } catch (DriverException $driverException) {
            $this->assertSame('42501', $driverException->getSQLState());
        }
    }

    /**
     * @return iterable<string, array{string|null, string|null}>
     */
    public static function provideTheDatabaseRefusesARowOfSomebodyElseCases(): iterable
    {
        yield 'of another organization' => [
            FixedTenantContext::ORGANIZATION_ID, FixedTenantContext::OTHER_ORGANIZATION_ID,
        ];
        yield 'of nobody, from an organization' => [FixedTenantContext::ORGANIZATION_ID, null];
        yield 'of an organization, from nobody' => [null, FixedTenantContext::ORGANIZATION_ID];
    }
}
