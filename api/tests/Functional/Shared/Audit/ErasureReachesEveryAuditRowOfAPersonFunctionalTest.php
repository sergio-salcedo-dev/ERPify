<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Shared\Audit;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\DriverException;
use Erpify\Shared\Audit\Application\AuditActorAnonymiser;
use Erpify\Shared\Audit\Application\AuditResourceAnonymiser;
use Erpify\Shared\Audit\Application\AuditSubjectRowLock;
use Erpify\Shared\Audit\Domain\AuditResource;
use Erpify\Shared\Audit\Infrastructure\Persistence\DbalAuditActorAnonymiser;
use Erpify\Shared\Audit\Infrastructure\Persistence\DbalAuditResourceAnonymiser;
use Erpify\Shared\Audit\Infrastructure\Persistence\DbalAuditSubjectRowLock;
use Erpify\Shared\Tenancy\Infrastructure\Dbal\RowSecurityOrganization;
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
 * An identity is erased from the trail of every organization and from the rows of none, by the application's own role,
 * whoever asked: a request acts for one organization and the re-sweep for nobody. A pass that a policy stopped would
 * report zero rows and no error, which reads exactly like a person who was never there.
 *
 * @internal
 */
#[CoversClass(DbalAuditActorAnonymiser::class)]
#[CoversClass(DbalAuditResourceAnonymiser::class)]
#[CoversClass(DbalAuditSubjectRowLock::class)]
#[CoversClass(RowSecurityOrganization::class)]
final class ErasureReachesEveryAuditRowOfAPersonFunctionalTest extends KernelTestCase
{
    use PlantsAuditRowsOfEveryone;
    use ResolvesContainerServices;
    use SeatsAnOrganization;

    private Connection $connection;

    private string $person;

    #[Override]
    protected function setUp(): void
    {
        self::bootKernel();
        $this->connection = $this->service(Connection::class);
        $this->person = Uuid::generate();
    }

    protected function tearDown(): void
    {
        while ($this->connection->isTransactionActive()) {
            $this->connection->rollBack();
        }

        $this->removeThePlanted();
        parent::tearDown();
    }

    #[DataProvider('provideWhoeverAsksCases')]
    #[Test]
    public function thePersonIsRewrittenAsAnActorEverywhere(?string $askedBy): void
    {
        $rows = $this->plantOneOfEach(['actor_type' => 'user', 'actor_id' => $this->person]);
        $others = $this->plantOneOfEach(['actor_type' => 'user', 'actor_id' => Uuid::generate()]);
        $before = $this->columnOf($others, 'actor_id');
        $this->actFor($askedBy);
        $anonymiser = $this->service(AuditActorAnonymiser::class);

        $trail = $anonymiser->trailOf($this->person);
        $this->assertSame([3, 2], [$trail->rows, $trail->organizations], 'one row is of no organization');
        $result = $anonymiser->anonymise($this->person);

        $this->assertSame(3, $result->affectedRows);
        $this->assertSame(\array_fill_keys(\array_keys($rows), $result->pseudonym), $this->columnOf($rows, 'actor_id'));
        $this->assertTheRowsKeepTheirHolder($rows);
        $this->assertSame($before, $this->columnOf($others, 'actor_id'), 'nobody else is rewritten');
    }

    #[DataProvider('provideWhoeverAsksCases')]
    #[Test]
    public function thePersonIsRewrittenAsTheSubjectEverywhere(?string $askedBy): void
    {
        $rows = $this->plantOneOfEach(['resource_type' => 'User', 'resource_id' => $this->person]);
        $pseudonym = Uuid::generate();
        $this->actFor($askedBy);

        $rewritten = $this->service(AuditResourceAnonymiser::class)->anonymise(
            AuditResource::of('User', $this->person),
            $pseudonym,
        );

        $this->assertSame(3, $rewritten);
        $this->assertSame(\array_fill_keys(\array_keys($rows), $pseudonym), $this->columnOf($rows, 'resource_id'));
        $this->assertTheRowsKeepTheirHolder($rows);
    }

    /** The lock orders the two passes, so a row it cannot see is one two erasures may take in opposite orders. */
    #[DataProvider('provideWhoeverAsksCases')]
    #[Test]
    public function theRowsAreLockedWhoeverHoldsThem(?string $askedBy): void
    {
        $this->plantOneOfEach(['resource_type' => 'User', 'resource_id' => $this->person]);
        $this->actFor($askedBy);
        $this->connection->beginTransaction();

        $this->service(AuditSubjectRowLock::class)->lock(AuditResource::of('User', $this->person));

        $free = $this->owner()->fetchFirstColumn(
            'SELECT id FROM audit_log WHERE resource_id = ? FOR UPDATE SKIP LOCKED',
            [$this->person],
        );
        $this->assertSame([], $free, 'a row left free would be listed');
        $this->connection->rollBack();
        $this->assertCount(3, $this->owner()->fetchFirstColumn(
            'SELECT id FROM audit_log WHERE resource_id = ? FOR UPDATE SKIP LOCKED',
            [$this->person],
        ), 'the premise: nobody else holds them');
    }

    /**
     * @return iterable<string, array{string|null}>
     */
    public static function provideWhoeverAsksCases(): iterable
    {
        yield 'a request of one organization' => [FixedTenantContext::ORGANIZATION_ID];
        yield 'work that acts for nobody' => [null];
    }

    /** The reach is of the rows that name the person, and it ends with the work. */
    #[Test]
    public function theReachShowsNoOtherRowAndEndsWithTheWork(): void
    {
        $rows = $this->plantOneOfEach(['actor_type' => 'user', 'actor_id' => $this->person]);
        $others = $this->plantOneOfEach(['actor_type' => 'user', 'actor_id' => Uuid::generate()]);
        $seen = fn (): array => $this->connection->fetchFirstColumn(
            'SELECT id FROM audit_log WHERE id IN (?, ?, ?, ?, ?, ?) ORDER BY id',
            [...\array_values($rows), ...\array_values($others)],
        );
        \sort($rows);

        $this->assertSame([], $seen());
        $this->assertSame($rows, $this->rowSecurity()->reachingRowsNaming([$this->person], $seen));
        $this->assertSame([], $seen());
    }

    /** What the work writes has to go on naming somebody it reaches, so it cannot hand a row to anybody else. */
    #[Test]
    public function aRowIsNotRewrittenToNameSomebodyOutOfReach(): void
    {
        $rows = $this->plantOneOfEach(['actor_type' => 'user', 'actor_id' => $this->person]);
        $this->enterOrganization();

        try {
            $this->rowSecurity()->reachingRowsNaming([$this->person], fn (): int|string => $this->connection->update(
                'audit_log',
                ['actor_id' => Uuid::generate()],
                ['id' => $rows['theirs']],
            ));
            $this->fail('The database took it.');
        } catch (DriverException $driverException) {
            $this->assertSame('42501', $driverException->getSQLState());
        }
    }

    private function actFor(?string $organizationId): void
    {
        if (null !== $organizationId) {
            $this->enterOrganization($organizationId);
        }
    }

    /**
     * @param array{mine: string, theirs: string, nobodys: string} $rows
     */
    private function assertTheRowsKeepTheirHolder(array $rows): void
    {
        $this->assertSame([
            'mine' => FixedTenantContext::ORGANIZATION_ID,
            'theirs' => FixedTenantContext::OTHER_ORGANIZATION_ID,
            'nobodys' => null,
        ], $this->columnOf($rows, 'organization_id'));
    }
}
