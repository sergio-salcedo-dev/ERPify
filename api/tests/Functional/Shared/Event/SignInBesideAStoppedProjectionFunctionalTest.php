<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Shared\Event;

use Doctrine\DBAL\Connection;
use Erpify\Backoffice\Bank\Domain\Event\BankCreatedDomainEvent;
use Erpify\Shared\Event\Application\ProjectionRunner;
use Erpify\Shared\Event\Domain\Exception\CorruptEventStoreRow;
use Erpify\Shared\Event\Infrastructure\Messenger\RunProjectionsOnDomainEvent;
use Erpify\Tests\Functional\Gate\TenantIsolation\SeededOrganization;
use Erpify\Tests\Functional\Gate\TenantIsolation\TenantRows;
use Erpify\Tests\Functional\Gate\TenantIsolation\TwoOrganizations;
use Erpify\Tests\Functional\ResolvesContainerServices;
use Erpify\Tests\Support\Database\OwnerConnection;
use Override;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * The event of a session is handled inside the transaction of the sign-in, so whatever its handlers do there is done
 * to the person. A projection stopped by one organization's record is none of the business of anybody signing in.
 *
 * @internal
 */
#[CoversClass(RunProjectionsOnDomainEvent::class)]
#[CoversClass(ProjectionRunner::class)]
final class SignInBesideAStoppedProjectionFunctionalTest extends WebTestCase
{
    use ResolvesContainerServices;

    private KernelBrowser $client;

    private Connection $owner;

    private TenantRows $rows;

    private SeededOrganization $theirs;

    private SeededOrganization $mine;

    #[Override]
    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->client->disableReboot();
        $this->rows = new TenantRows(self::getContainer());
        [$this->theirs, $this->mine] = (new TwoOrganizations(self::getContainer(), $this->rows))->seed();
        $this->owner = OwnerConnection::openBeside($this->service(Connection::class));
    }

    protected function tearDown(): void
    {
        $this->owner->close();
        $this->rows->empty();
        parent::tearDown();
    }

    #[Test]
    public function aRecordNobodyCanReadStopsNobodyOfAnotherOrganization(): void
    {
        $this->owner->executeStatement(
            'UPDATE event_store SET event_version = 99 WHERE tenant_id = ? AND event_name = ?',
            [$this->theirs->id, BankCreatedDomainEvent::eventName()],
        );
        $this->owner->executeStatement('UPDATE projection_checkpoint SET last_sequence = 0');

        $row = $this->owner->fetchOne('SELECT MIN(sequence) FROM event_store WHERE event_version = 99');
        $this->assertIsNumeric($row);
        $stopped = '';

        try {
            $this->service(ProjectionRunner::class)->catchUp('bank_count');
        } catch (CorruptEventStoreRow $unreadable) {
            $stopped = $unreadable->getMessage();
        }

        $this->assertStringContainsString(
            \sprintf('row %d', $row),
            $stopped,
            'the projection cannot go past the record, and whoever repairs it is told which one it is',
        );

        $this->assertSignsIn($this->mine);
    }

    #[Test]
    public function aTransactionThatHoldsAProjectionMakesNobodyWait(): void
    {
        // Whoever waited for it would be let go by this, and would find it gone below.
        $this->owner->executeStatement("SET idle_in_transaction_session_timeout = '3s'");
        $this->owner->beginTransaction();
        $held = $this->owner->fetchFirstColumn('SELECT name FROM projection_checkpoint FOR UPDATE');
        $this->assertNotSame([], $held, 'the premise: there is a projection to hold');

        $this->assertSignsIn($this->mine);
        $this->assertSame($held, $this->owner->fetchFirstColumn('SELECT name FROM projection_checkpoint'));
    }

    private function assertSignsIn(SeededOrganization $organization): void
    {
        $this->client->jsonRequest('POST', '/api/v1/backoffice/login', [
            'email' => \strtolower('administrator-' . $organization->value('token')) . '@erpify.test',
            'password' => TwoOrganizations::PASSWORD,
        ], ['HTTP_ORIGIN' => 'http://localhost']);

        $this->assertSame(
            \Symfony\Component\HttpFoundation\Response::HTTP_NO_CONTENT,
            $this->client->getResponse()->getStatusCode(),
            (string) $this->client->getResponse()->getContent(),
        );
    }
}
