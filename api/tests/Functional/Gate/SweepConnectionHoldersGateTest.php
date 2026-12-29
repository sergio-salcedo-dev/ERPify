<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Gate;

use Erpify\Backoffice\Bank\Infrastructure\Projection\DbalBankCountReadModel;
use Erpify\Backoffice\BankAccount\Application\EraseBankAccountSubject;
use Erpify\Backoffice\BankAccount\Infrastructure\Cli\EraseBankAccountSubjectCommand;
use Erpify\Backoffice\BankAccount\Infrastructure\Persistence\DbalBankAccountHistory;
use Erpify\Tests\Support\AllowlistFile;
use Erpify\Tests\Support\RepositoryRoot;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Test;
use SimpleXMLElement;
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

        $this->assertSame($listed, $this->holders($this->container(), self::SWEEP));
    }

    /**
     * The history of an account answers for any id in any organization, so what reaches it is the operator's command
     * and nothing a request does.
     */
    #[Test]
    public function theHistoryOfAnAccountIsReachedByTheErasureCommandAlone(): void
    {
        $container = $this->container();

        $this->assertSame([EraseBankAccountSubject::class], $this->holders($container, DbalBankAccountHistory::class));
        $this->assertSame(
            [EraseBankAccountSubjectCommand::class],
            $this->holders($container, EraseBankAccountSubject::class),
        );
    }

    /** The reader above answers with an empty list for a container it cannot read, so it is shown to find holders. */
    #[Test]
    public function theReaderFindsWhoeverHoldsAConnection(): void
    {
        $container = $this->container();
        $known = $this->holders($container, 'doctrine.dbal.default_connection');

        $this->assertContains(DbalBankCountReadModel::class, $known);
        $this->assertCount(1, $container->xpath(\sprintf('//*[@id="%s"][@class]', self::SWEEP)) ?: []);

        $planted = new SimpleXMLElement(
            '<container><services>'
            . '<service id="a" class="Erpify\A"><argument type="service" id="s"/></service>'
            . '<service id="b" class="Erpify\B"><argument type="collection"><argument type="service_closure" id="s"/>'
            . '</argument></service>'
            . '<service id="c" class="Erpify\C"><call method="with"><argument type="service" id="s"/></call></service>'
            . '<service id="d" class="Erpify\D"><argument>s</argument></service>'
            . '<service id="e" class="Vendor\E"><argument type="service" id="s"/></service>'
            . '<service id=".service_locator.x"><argument type="service_closure" id="s"/></service>'
            . '<service id="f" class="Erpify\F"><argument type="service" id=".service_locator.x"/></service>'
            . '</services></container>',
        );

        $this->assertSame(['Erpify\A', 'Erpify\B', 'Erpify\C', 'Erpify\F'], $this->holders($planted, 's'));
    }

    /**
     * @return list<string> the classes of the application among the services that reference one, directly or through
     *                      a locator of their own
     */
    private function holders(SimpleXMLElement $container, string $service): array
    {
        $holders = [];
        $query = \sprintf('//*[local-name()="service"][.//*[@id="%s"]]', $service);

        foreach ($container->xpath($query) ?: [] as $holder) {
            $class = (string) $holder['class'];
            $id = (string) $holder['id'];

            if (\str_starts_with($class, 'Erpify\\')) {
                $holders[] = $class;
            } elseif (\str_starts_with($id, '.service_locator.')) {
                $holders = [...$holders, ...$this->holders($container, $id)];
            }
        }

        \sort($holders);

        return \array_values(\array_unique($holders));
    }

    private function container(): SimpleXMLElement
    {
        self::bootKernel(['debug' => true]);
        $dump = self::getContainer()->getParameter('debug.container.dump');
        $this->assertIsString($dump);
        $xml = \simplexml_load_file($dump);
        $this->assertInstanceOf(SimpleXMLElement::class, $xml);

        return $xml;
    }
}
