<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Shared\Persistence\Infrastructure\Role;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\DriverException;
use Erpify\Shared\Persistence\Infrastructure\Role\DatabaseCredential;
use Erpify\Shared\Persistence\Infrastructure\Role\DatabaseRoleProvisioner;
use Erpify\Shared\Persistence\Infrastructure\Role\ScramVerifier;
use Erpify\Tests\Unit\Shared\Persistence\Double\StubDriverException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * A run over another database of the same server creates the role between this run's look and its own `CREATE ROLE`:
 * two sessions a test over one connection cannot interleave.
 *
 * @internal
 */
#[CoversClass(DatabaseRoleProvisioner::class)]
final class DatabaseRoleProvisionerTest extends TestCase
{
    /** @var list<string> */
    private array $statements = [];

    #[DataProvider('provideARoleAnotherRunCreatedIsReadLikeAnyOtherCases')]
    #[Test]
    public function aRoleAnotherRunCreatedIsReadLikeAnyOther(string $sqlState): void
    {
        $this->provisionerRefusedWith($sqlState)->provision(...$this->credentials());

        $this->assertContains('ALTER ROLE "probe_app" LOGIN NOSUPERUSER NOCREATEDB NOCREATEROLE NOREPLICATION '
            . "NOBYPASSRLS VALID UNTIL 'infinity'", $this->statements, 'the attributes the other run left');
        $this->assertStringStartsWith('ALTER ROLE "probe_app" PASSWORD', $this->statements[2] ?? '');
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideARoleAnotherRunCreatedIsReadLikeAnyOtherCases(): iterable
    {
        yield 'already committed' => ['42710'];
        yield 'committed while this run waited' => ['23505'];
    }

    #[Test]
    public function anyOtherRefusalIsNotSwallowed(): void
    {
        $this->expectException(DriverException::class);

        $this->provisionerRefusedWith('42501')->provision(...$this->credentials());
    }

    /**
     * @return array{DatabaseCredential, DatabaseCredential}
     */
    private function credentials(): array
    {
        return [
            DatabaseCredential::fromUrl('RUNTIME', 'postgresql://probe_app:first@database/db'),
            DatabaseCredential::fromUrl('SWEEP', 'postgresql://probe_sweep:second@database/db'),
        ];
    }

    private function provisionerRefusedWith(string $sqlState): DatabaseRoleProvisioner
    {
        $connection = $this->createStub(Connection::class);
        $connection->method('fetchOne')->willReturn('owner');
        $connection->method('fetchFirstColumn')->willReturn([]);
        $connection->method('quoteSingleIdentifier')->willReturnCallback(
            static fn (string $name): string => '"' . $name . '"',
        );
        $connection->method('quote')->willReturnCallback(static fn (string $value): string => "'" . $value . "'");
        $connection->method('transactional')->willReturnCallback(static fn (callable $work): mixed => $work());
        $connection->method('fetchAssociative')->willReturnOnConsecutiveCalls(
            false,
            ['rolpassword' => ScramVerifier::of('another'), 'as_expected' => false],
            ['rolpassword' => ScramVerifier::of('second'), 'as_expected' => true],
        );
        $connection->method('executeStatement')->willReturnCallback(function (string $sql) use ($sqlState): int {
            $this->statements[] = $sql;

            if (\str_starts_with($sql, 'CREATE ROLE')) {
                throw new DriverException(new StubDriverException('refused', $sqlState), null);
            }

            return 0;
        });

        return new DatabaseRoleProvisioner($connection);
    }
}
