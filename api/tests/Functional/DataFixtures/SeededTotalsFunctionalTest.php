<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\DataFixtures;

use Erpify\Shared\Access\Domain\Role;
use Erpify\Tests\Functional\AuthenticatesFunctionalRequests;
use Erpify\Tests\Functional\Gate\TenantIsolation\TenantRows;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Process\Process;

/**
 * The development seed as `make db.load.fixtures` leaves it: loaded, and then the read models built from what it
 * recorded. The Behat lane empties the log after loading, so no scenario sees these totals.
 *
 * @internal
 */
#[CoversNothing]
final class SeededTotalsFunctionalTest extends WebTestCase
{
    use AuthenticatesFunctionalRequests;

    private const string SECOND_ORGANIZATION = '0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4ab0';

    protected function tearDown(): void
    {
        $rows = new TenantRows(self::getContainer());
        $rows->empty();
        parent::tearDown();
    }

    #[Test]
    public function eachOrganizationIsToldItsOwnTotal(): void
    {
        $this->console(
            'bin/as-database-owner',
            PHP_BINARY,
            'bin/console',
            'hautelook:fixtures:load',
            '--purge-with-truncate',
        );
        $this->console(PHP_BINARY, 'bin/console', 'event:projection:rebuild', '--all');
        $client = self::createClient();
        $client->disableReboot();

        $this->authenticateAs($client, 'admin@erpify.test', [Role::ADMIN->value]);
        $this->assertSame(['total' => 31], $this->banksCounted($client));

        $this->authenticateAs($client, 'olga@erpify.test', [Role::ADMIN->value], self::SECOND_ORGANIZATION);
        $this->assertSame(['total' => 3], $this->banksCounted($client));
    }

    private function banksCounted(KernelBrowser $client): mixed
    {
        $client->request('GET', '/api/v1/backoffice/banks/count');
        self::assertResponseIsSuccessful();

        return \json_decode((string) $client->getResponse()->getContent(), true);
    }

    private function console(string ...$command): void
    {
        $process = new Process(
            [...\array_values($command), '--no-interaction', '--quiet'],
            \dirname(__DIR__, 3),
            ['APP_ENV' => 'test'],
            timeout: null,
        );
        $process->run();

        $this->assertTrue($process->isSuccessful(), $process->getErrorOutput());
    }
}
