<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Gate;

use Doctrine\DBAL\Connection;
use Erpify\Backoffice\Bank\Infrastructure\Projection\DbalBankCountReadModel;
use Erpify\Backoffice\BankAccount\Application\EraseBankAccountSubject;
use Erpify\Backoffice\BankAccount\Infrastructure\Cli\EraseBankAccountSubjectCommand;
use Erpify\Backoffice\BankAccount\Infrastructure\Persistence\DbalBankAccountHistory;
use Erpify\Tests\Support\AllowlistFile;
use Erpify\Tests\Support\DumpedContainer;
use Erpify\Tests\Support\RepositoryRoot;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Which services are built with the connection no row-level security policy holds, asked of the compiled container:
 * however the wiring is spelled — a parameter's name, an attribute, a line of configuration — it ends there as one
 * reference. Each is a line of `api/.tenant-bypass-allowlist`.
 *
 * **What a green does not prove:** a service that asks the registry for the connection by name holds no reference to
 * it, which {@see \Erpify\Tests\Unit\Gate\DatabaseRoleHoldersGateTest} reads in the source; and the container is the
 * test one, so wiring under another environment is that gate's too.
 *
 * @internal
 */
#[CoversNothing]
final class SweepConnectionHoldersGateTest extends KernelTestCase
{
    private const string SWEEP = 'doctrine.dbal.sweep_connection';

    #[Test]
    public function everyServiceBuiltWithTheSweepConnectionIsListed(): void
    {
        $listed = [];

        foreach (AllowlistFile::entries(RepositoryRoot::path() . '/api/.tenant-bypass-allowlist') as $line) {
            if (1 === \preg_match('/^(\S+)\.php::sweep connection\s+=>\s+\S/', $line, $match)) {
                $listed[] = 'Erpify\\' . \str_replace('/', '\\', $match[1]);
            }
        }

        \sort($listed);

        $this->assertSame($listed, $this->container()->holdersOf(self::SWEEP));
    }

    /**
     * The history of an account answers for any id in any organization, so what reaches it is the operator's command
     * and nothing a request does.
     */
    #[Test]
    public function theHistoryOfAnAccountIsReachedByTheErasureCommandAlone(): void
    {
        $container = $this->container();

        $this->assertSame([EraseBankAccountSubject::class], $container->holdersOf(DbalBankAccountHistory::class));
        $this->assertSame(
            [EraseBankAccountSubjectCommand::class],
            $container->holdersOf(EraseBankAccountSubject::class),
        );
    }

    /** The reader above answers with an empty list for a container it cannot read, so it is shown to find holders. */
    #[Test]
    public function theReaderFindsWhoeverHoldsAConnection(): void
    {
        $container = $this->container();
        $known = $container->holdersOf('doctrine.dbal.default_connection');

        $this->assertContains(DbalBankCountReadModel::class, $known);
        $this->assertContains(self::SWEEP, $container->servicesOf(Connection::class));
    }

    private function container(): DumpedContainer
    {
        self::bootKernel(['debug' => true]);

        return DumpedContainer::at(self::getContainer()->getParameter('debug.container.dump'));
    }
}
