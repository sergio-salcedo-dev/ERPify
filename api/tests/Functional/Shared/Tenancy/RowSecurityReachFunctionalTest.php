<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Shared\Tenancy;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\DriverException;
use Erpify\Shared\Tenancy\Infrastructure\Dbal\RowSecurityOrganization;
use Erpify\Shared\Tenancy\Infrastructure\Dbal\RowSecuritySetting;
use Erpify\Shared\Tenancy\Infrastructure\ScopedTenantContext;
use Erpify\Shared\Uuid\Domain\InvalidUuidException;
use Erpify\Shared\Uuid\Domain\Uuid;
use Erpify\Tests\Functional\ResolvesContainerServices;
use Override;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * What the application's connection holds beside the organization, a proven key, the people of an erasure and the
 * events of a projection, as PostgreSQL answers it: each for its own work alone, and all told again together whenever
 * the server may have lost them. The organization by itself is {@see RowSecurityConnectionFunctionalTest}'s.
 *
 * @internal
 *
 * @SuppressWarnings("PHPMD.TooManyPublicMethods")
 */
#[CoversClass(RowSecuritySetting::class)]
#[CoversClass(RowSecurityOrganization::class)]
final class RowSecurityReachFunctionalTest extends KernelTestCase
{
    use ResolvesContainerServices;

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
    }

    protected function tearDown(): void
    {
        while ($this->connection->isTransactionActive()) {
            $this->connection->rollBack();
        }

        parent::tearDown();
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

    /** What a projection reads follows the work like the rest, and a value that is no list of names opens nothing. */
    #[Test]
    public function theEventsOfAProjectionEndWithItsReadAndAreUndoneWithItsTransaction(): void
    {
        $organization = $this->service(RowSecurityOrganization::class);
        $events = fn (): mixed => $this->connection->fetchOne('SELECT events_being_projected()::text');

        $this->assertSame('{a.b,c.d-e}', $organization->projecting(['a.b', 'c.d-e'], $events));
        $this->assertNull($events());

        $this->connection->beginTransaction();

        try {
            $organization->projecting(['a.b'], fn (): mixed => $this->connection->fetchOne('SELECT 1 / 0'));
            $this->fail('the division did not fail');
        } catch (DriverException) {
            $this->connection->rollBack();
        }

        $this->assertNull($events());
        $this->connection->beginTransaction();
        $this->connection->fetchOne('SELECT set_config(?, ?, true)', [RowSecuritySetting::PROJECTED_EVENTS, '{']);
        $this->assertNull($events());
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

    private function enter(string $organizationId): void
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
}
