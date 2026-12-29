<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Shared\Event;

use Doctrine\DBAL\Connection;
use Erpify\Shared\Event\Infrastructure\Messenger\Maintenance\CatchUpProjectionsHandler;
use Erpify\Tests\Functional\Gate\TenantIsolation\TenantRows;
use Erpify\Tests\Functional\Gate\TenantIsolation\TwoOrganizations;
use Erpify\Tests\Functional\ResolvesContainerServices;
use Erpify\Tests\Support\Database\OwnerConnection;
use Override;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The tick that projects what nobody delivers any more, over the guard that refuses an older release: it moves the
 * same checkpoints on the application's own connection, with no organization in context.
 *
 * @internal
 */
#[CoversClass(CatchUpProjectionsHandler::class)]
final class CatchUpTickOverTwoOrganizationsFunctionalTest extends KernelTestCase
{
    use ResolvesContainerServices;

    private TenantRows $rows;

    #[Override]
    protected function setUp(): void
    {
        $this->rows = new TenantRows(self::getContainer());
    }

    #[Override]
    protected function tearDown(): void
    {
        $this->rows->empty();
        parent::tearDown();
    }

    #[Test]
    public function theTickMovesTheCheckpointsOfThisRelease(): void
    {
        $organizations = new TwoOrganizations(self::getContainer(), $this->rows);
        $seeded = $organizations->seed();
        $owner = OwnerConnection::beside($this->service(Connection::class));
        $owner->executeStatement('UPDATE projection_checkpoint SET last_sequence = 0');
        $owner->executeStatement('DELETE FROM bank_count');

        ($this->service(CatchUpProjectionsHandler::class))();

        foreach ($seeded as $organization) {
            $this->assertSame($organization->banks, $owner->fetchOne(
                'SELECT total FROM bank_count WHERE organization_id = ?',
                [$organization->id],
            ));
        }

        $this->assertSame(0, $owner->fetchOne('SELECT COUNT(*) FROM projection_checkpoint WHERE last_sequence = 0'));
    }
}
