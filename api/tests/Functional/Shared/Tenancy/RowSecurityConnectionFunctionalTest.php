<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Shared\Tenancy;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\DriverException;
use Erpify\Shared\Tenancy\Infrastructure\Dbal\RowSecurityConnection;
use Erpify\Shared\Tenancy\Infrastructure\Dbal\RowSecurityDriver;
use Erpify\Shared\Tenancy\Infrastructure\Dbal\RowSecurityMiddleware;
use Erpify\Shared\Tenancy\Infrastructure\Dbal\RowSecurityOrganization;
use Erpify\Shared\Tenancy\Infrastructure\Dbal\RowSecuritySetting;
use Erpify\Shared\Tenancy\Infrastructure\Dbal\RowSecurityStatement;
use Erpify\Shared\Tenancy\Infrastructure\ScopedTenantContext;
use Erpify\Shared\Uuid\Domain\InvalidUuidException;
use Erpify\Shared\Uuid\Domain\Uuid;
use Erpify\Tests\Functional\ResolvesContainerServices;
use Erpify\Tests\Support\Database\OwnerConnection;
use Override;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The application's connection as PostgreSQL answers it: whichever way a unit of work begins, fails or ends, the
 * next statement runs for the organization in context at that moment, and for nobody when there is none.
 *
 * `current_organization()` is what every policy compares with, so it is asked instead of a table; the rows of one
 * are counted where a refusal to write is the subject.
 *
 * @internal
 *
 * @SuppressWarnings("PHPMD.TooManyPublicMethods")
 */
#[CoversClass(RowSecurityMiddleware::class)]
#[CoversClass(RowSecurityDriver::class)]
#[CoversClass(RowSecurityConnection::class)]
#[CoversClass(RowSecurityStatement::class)]
#[CoversClass(RowSecuritySetting::class)]
#[CoversClass(RowSecurityOrganization::class)]
final class RowSecurityConnectionFunctionalTest extends KernelTestCase
{
    use ResolvesContainerServices;

    private const string INSERT_BANK = 'INSERT INTO bank (id, organization_id, name, name_normalized, short_name, '
        . "created_at, updated_at) VALUES (gen_random_uuid(), ?, 'Row', 'row', 'ROW', now(), now())";

    private Connection $connection;

    private string $first;

    private string $second;

    #[Override]
    protected function setUp(): void
    {
        self::bootKernel();
        $this->connection = $this->service(Connection::class);
        $this->first = Uuid::generate();
        $this->second = Uuid::generate();

        foreach ([$this->first, $this->second] as $organizationId) {
            OwnerConnection::beside($this->connection)->executeStatement(
                "INSERT INTO organization (id, name, created_at, updated_at) VALUES (?, 'Policy', now(), now())",
                [$organizationId],
            );
        }
    }

    protected function tearDown(): void
    {
        while ($this->connection->isTransactionActive()) {
            $this->connection->rollBack();
        }

        $owner = OwnerConnection::beside($this->connection);

        foreach (['bank' => 'organization_id', 'organization' => 'id'] as $table => $column) {
            $owner->executeStatement(
                \sprintf('DELETE FROM %s WHERE %s IN (?, ?)', $table, $column),
                [$this->first, $this->second],
            );
        }

        parent::tearDown();
    }

    #[Test]
    public function everyStatementRunsForTheOrganizationInContextAtThatMoment(): void
    {
        $this->assertNull($this->seen());

        $this->enter($this->first);
        $this->assertSame($this->first, $this->seen());

        $this->enter($this->second);
        $this->assertSame($this->second, $this->seen());

        $this->enter(null);
        $this->assertNull($this->seen());
    }

    #[Test]
    public function aStatementPreparedForOneOrganizationRunsForWhoeverIsInContextWhenItIsExecuted(): void
    {
        $this->enter($this->first);
        $statement = $this->connection->prepare('SELECT current_organization()');
        $this->assertSame($this->first, $statement->executeQuery()->fetchOne());

        $this->enter(null);

        $this->assertNull($statement->executeQuery()->fetchOne());
    }

    #[Test]
    public function withNobodyInContextThereAreNoRowsAndNoneCanBeWritten(): void
    {
        $this->plantABankOfEach();
        $this->assertSame(0, $this->connection->fetchOne('SELECT COUNT(*) FROM bank'));
        $this->assertSame(0, $this->connection->executeStatement("UPDATE bank SET name = 'Taken'"));
        $this->assertSame(0, $this->connection->executeStatement('DELETE FROM bank'));
        $this->assertAWriteIsRefused($this->first);
    }

    #[Test]
    public function anOrganizationReachesItsOwnRowsAndWritesNoneForAnother(): void
    {
        $this->plantABankOfEach();
        $this->enter($this->first);

        $this->assertSame([$this->first], $this->connection->fetchFirstColumn('SELECT organization_id FROM bank'));
        $this->assertAWriteIsRefused($this->second);
    }

    /**
     * What is not an id is nobody, exactly like its absence: neither an error a caller could take for a broken
     * query, nor a value that compares with anything.
     */
    #[DataProvider('provideAValueThatIsNotAnIdCountsAsNobodyCases')]
    #[Test]
    public function aValueThatIsNotAnIdCountsAsNobody(string $value): void
    {
        $this->plantABankOfEach();
        $this->enter($value);
        $this->assertSame('', $this->held());
        $this->assertSame(0, $this->connection->fetchOne('SELECT COUNT(*) FROM bank'));

        $this->connection->beginTransaction();
        $this->connection->executeStatement(
            'SELECT set_config(?, ?, true)',
            [RowSecuritySetting::NAME, $value],
        );
        $this->assertSame($value, $this->held(), 'the premise: the server holds the malformed value');
        $this->assertSame(0, $this->connection->fetchOne('SELECT COUNT(*) FROM bank'));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideAValueThatIsNotAnIdCountsAsNobodyCases(): iterable
    {
        yield 'empty' => [''];
        yield 'a word' => ['nope'];
        yield 'an id cut short' => ['0190a1b2-c3d4-7e5f-8a9b'];
        yield 'a quote' => ["' OR true --"];
    }

    /** PostgreSQL undoes the setting with the transaction it was sent in, so what it holds afterwards is unknown. */
    #[Test]
    public function aRolledBackTransactionLeavesNothingBehind(): void
    {
        $this->enter($this->first);
        $this->assertSame($this->first, $this->seen());

        $this->connection->beginTransaction();
        $this->enter(null);
        $this->assertNull($this->seen());
        $this->connection->rollBack();

        $this->assertNull($this->seen(), 'the rollback brought the first organization back');
    }

    #[Test]
    public function aRolledBackSavepointLeavesNothingBehind(): void
    {
        $this->connection->beginTransaction();
        $this->enter($this->first);
        $this->assertSame($this->first, $this->seen());

        $this->connection->beginTransaction();
        $this->enter(null);
        $this->assertNull($this->seen());
        $this->connection->rollBack();

        $this->assertNull($this->seen(), 'the savepoint brought the first organization back');
        $this->connection->commit();
        $this->assertNull($this->seen());
    }

    /**
     * After an error the transaction takes no statement but the one that unwinds it, so nothing may be sent ahead of
     * that one, although the organization changed since the failure.
     */
    #[Test]
    public function aFailureInsideWorkForANamedOrganizationUnwindsToItsSavepoint(): void
    {
        $this->enter($this->first);
        $this->connection->beginTransaction();
        $this->assertSame($this->first, $this->seen());
        $this->connection->beginTransaction();

        try {
            $this->service(RowSecurityOrganization::class)->actingFor(
                $this->second,
                fn (): mixed => $this->connection->fetchOne('SELECT 1 / 0'),
            );
            $this->fail('the division did not fail');
        } catch (DriverException) {
            $this->connection->rollBack();
        }

        $this->assertSame($this->first, $this->seen());
    }

    /** The same, for an unwinding statement something ahead of the driver has commented. */
    #[Test]
    public function aCommentedUnwindingStatementHasNothingSentAheadOfIt(): void
    {
        $this->enter($this->first);
        $this->connection->executeStatement('BEGIN');

        try {
            $this->connection->fetchOne('SELECT 1 / 0');
            $this->fail('the division did not fail');
        } catch (DriverException) {
            $this->enter($this->second);
            $this->connection->executeStatement('/* traced */ ROLLBACK');
        }

        $this->assertSame($this->second, $this->seen());
    }

    #[Test]
    public function aNewSessionIsToldItsOrganizationAgain(): void
    {
        $this->enter($this->first);
        $this->assertSame($this->first, $this->seen());
        $before = $this->connection->fetchOne('SELECT pg_backend_pid()');

        $this->connection->close();

        $this->assertSame($this->first, $this->seen());
        $this->assertNotSame($before, $this->connection->fetchOne('SELECT pg_backend_pid()'));
    }

    /** A statement that resets the session by hand is followed by one that knows it. */
    #[DataProvider('provideASessionResetByHandIsNoticedCases')]
    #[Test]
    public function aSessionResetByHandIsNoticed(string $statement): void
    {
        $organization = $this->service(RowSecurityOrganization::class);
        $key = Uuid::generate();
        $this->enter($this->first);

        $seen = $organization->provenBy($key, fn (): mixed => $organization->reachingRowsNaming(
            [$this->second],
            function () use ($statement): array {
                $before = $this->live();
                $this->connection->executeStatement($statement);

                return [$before, $this->live()];
            },
        ));

        $all = [$this->first, $key, \sprintf('{%s}', $this->second)];
        $this->assertSame([$all, $all], $seen);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideASessionResetByHandIsNoticedCases(): iterable
    {
        yield 'RESET' => ['RESET ' . RowSecuritySetting::NAME];
        yield 'RESET ALL' => ['reset all'];
        yield 'after a block comment' => ["/* a\n */ RESET " . RowSecuritySetting::NAME];
        yield 'after a line comment' => ["-- a\n RESET " . RowSecuritySetting::NAME];
        yield 'DISCARD ALL' => ['DISCARD ALL'];
        yield 'SET' => ['SET ' . RowSecuritySetting::NAME . " = ''"];
    }

    #[Test]
    public function workForANamedOrganizationEndsWithTheWork(): void
    {
        $organization = $this->service(RowSecurityOrganization::class);
        $this->enter($this->first);

        $inside = $organization->actingFor($this->second, fn (): array => [
            $this->seen(),
            $organization->actingFor($this->first, $this->seen(...)),
            $this->seen(),
            $this->service(ScopedTenantContext::class)->organizationIdIfAny(),
        ]);

        $this->assertSame([$this->second, $this->first, $this->second, $this->first], $inside);
        $this->assertSame($this->first, $this->seen());
    }

    #[Test]
    public function workForANamedOrganizationEndsWhenItThrowsToo(): void
    {
        try {
            $this->service(RowSecurityOrganization::class)->actingFor(
                $this->second,
                static fn (): never => throw new RuntimeException('the work failed'),
            );
        } catch (RuntimeException $runtimeException) {
            $this->assertSame('the work failed', $runtimeException->getMessage());
        }

        $this->assertNull($this->seen());
    }

    #[Test]
    public function workIsNeverForSomethingThatIsNotAnId(): void
    {
        $this->expectException(InvalidUuidException::class);

        $this->service(RowSecurityOrganization::class)->actingFor('nope', $this->seen(...));
    }

    #[Test]
    public function aProvenKeyIsOnTheConnectionForItsReadAloneBesideTheOrganization(): void
    {
        $key = Uuid::generate();
        $read = fn (): array => [$this->seen(), $this->seenKey()];

        $this->assertSame([null, $key], $this->service(RowSecurityOrganization::class)->provenBy($key, $read));
        $this->assertSame([null, null], $read());

        $this->enter($this->first);
        $this->assertSame([$this->first, $key], $this->service(RowSecurityOrganization::class)->provenBy($key, $read));
        $this->assertSame([$this->first, null], $read());
    }

    #[Test]
    public function aProvenKeyDoesNotOutliveTheTransactionItsReadFailedIn(): void
    {
        $this->connection->beginTransaction();
        $this->connection->beginTransaction();

        try {
            $this->service(RowSecurityOrganization::class)->provenBy(
                Uuid::generate(),
                fn (): mixed => $this->connection->fetchOne('SELECT 1 / 0'),
            );
            $this->fail('the division did not fail');
        } catch (DriverException) {
            $this->connection->rollBack();
        }

        $this->assertNull($this->seenKey());
        $this->connection->commit();
        $this->assertNull($this->seenKey());
    }

    /** What the server holds is read there: a value that is not an id opens nothing and breaks no statement. */
    #[Test]
    public function aKeyThatIsNotAnIdProvesNothing(): void
    {
        $this->connection->beginTransaction();
        $this->assertNull($this->seenKey());
        $this->connection->executeStatement('SELECT set_config(?, ?, true)', [RowSecuritySetting::PROVEN_KEY, 'nope']);
        $this->assertNull($this->seenKey());
        $this->connection->rollBack();

        $this->expectException(InvalidUuidException::class);
        $this->service(RowSecurityOrganization::class)->provenBy('nope', $this->seenKey(...));
    }

    /** The setting of the people an erasure reaches follows the work like the organization's, and is undone like it. */
    #[Test]
    public function theReachOfAnErasureEndsWithTheWork(): void
    {
        $organization = $this->service(RowSecurityOrganization::class);
        $this->enter($this->first);

        $inside = $organization->reachingRowsNaming([$this->first, $this->second], fn (): array => [
            $this->reached(),
            $organization->reachingRowsNaming([$this->second], $this->reached(...)),
            $this->reached(),
            $this->seen(),
        ]);

        $both = \sprintf('{%s,%s}', $this->first, $this->second);
        $this->assertSame([$both, \sprintf('{%s}', $this->second), $both, $this->first], $inside);
        $this->assertNull($this->reached());
    }

    #[Test]
    public function theReachOfAnErasureEndsWhenTheWorkFailsAndItsTransactionIsRolledBack(): void
    {
        $this->connection->beginTransaction();

        try {
            $this->service(RowSecurityOrganization::class)->reachingRowsNaming(
                [$this->first],
                fn (): mixed => $this->connection->fetchOne('SELECT 1 / 0'),
            );
            $this->fail('the division did not fail');
        } catch (DriverException) {
            $this->connection->rollBack();
        }

        $this->assertNull($this->reached());
    }

    #[Test]
    public function anErasureNeverReachesSomethingThatIsNotAnId(): void
    {
        $this->expectException(InvalidUuidException::class);

        $this->service(RowSecurityOrganization::class)->reachingRowsNaming(['a,b'], $this->reached(...));
    }

    /**
     * An erasure reads by a key inside its reach, and a read by a key may meet an erasure: neither loses the other, and
     * each ends with its own work.
     */
    #[Test]
    public function aProvenKeyAndTheReachOfAnErasureLiveAtOnceNestedEitherWay(): void
    {
        $organization = $this->service(RowSecurityOrganization::class);
        $key = Uuid::generate();
        $person = \sprintf('{%s}', $this->second);
        $this->enter($this->first);

        $byKeyInside = $organization->reachingRowsNaming([$this->second], fn (): array => [
            $this->live(),
            $organization->provenBy($key, $this->live(...)),
            $this->live(),
        ]);
        $reachInside = $organization->provenBy($key, fn (): array => [
            $this->live(),
            $organization->reachingRowsNaming([$this->second], $this->live(...)),
            $this->live(),
        ]);

        $all = [$this->first, $key, $person];
        $reach = [$this->first, null, $person];
        $proven = [$this->first, $key, null];
        $this->assertSame([$reach, $all, $reach], $byKeyInside);
        $this->assertSame([$proven, $all, $proven], $reachInside);
        $this->assertSame([$this->first, null, null], $this->live());
    }

    /** The server undoes the three with the transaction they were sent in, so the three are sent again. */
    #[Test]
    public function aRollbackInTheMiddleLeavesTheThreeAsTheWorkNamesThem(): void
    {
        $organization = $this->service(RowSecurityOrganization::class);
        $key = Uuid::generate();
        $this->enter($this->first);
        $all = [$this->first, $key, \sprintf('{%s}', $this->second)];

        $seen = $organization->provenBy($key, fn (): mixed => $organization->reachingRowsNaming(
            [$this->second],
            function (): array {
                $this->connection->beginTransaction();
                $this->connection->beginTransaction();
                $inside = $this->live();
                $this->connection->rollBack();
                $afterTheSavepoint = $this->live();
                $this->connection->rollBack();

                return [$inside, $afterTheSavepoint, $this->live()];
            },
        ));

        $this->assertSame([$all, $all, $all], $seen);
        $this->assertSame([$this->first, null, null], $this->live());
    }

    /**
     * @return array{mixed, mixed, mixed} the organization, the key and the people the server compares rows with
     */
    private function live(): array
    {
        return [$this->seen(), $this->seenKey(), $this->reached()];
    }

    private function reached(): mixed
    {
        return $this->connection->fetchOne('SELECT people_being_erased()::text');
    }

    private function enter(?string $organizationId): void
    {
        $this->service(ScopedTenantContext::class)->enter($organizationId);
    }

    private function seen(): mixed
    {
        return $this->connection->fetchOne('SELECT current_organization()');
    }

    private function seenKey(): mixed
    {
        return $this->connection->fetchOne('SELECT proven_key()');
    }

    private function held(): mixed
    {
        return $this->connection->fetchOne('SELECT current_setting(?, true)', [RowSecuritySetting::NAME]);
    }

    private function plantABankOfEach(): void
    {
        foreach ([$this->first, $this->second] as $organizationId) {
            OwnerConnection::beside($this->connection)->executeStatement(self::INSERT_BANK, [$organizationId]);
        }
    }

    private function assertAWriteIsRefused(string $organizationId): void
    {
        try {
            $this->connection->executeStatement(self::INSERT_BANK, [$organizationId]);
        } catch (DriverException $driverException) {
            $this->assertSame('42501', $driverException->getSQLState());

            return;
        }

        $this->fail('a bank was written for an organization nobody acts for');
    }
}
