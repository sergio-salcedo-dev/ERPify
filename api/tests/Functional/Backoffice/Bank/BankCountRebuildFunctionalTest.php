<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Backoffice\Bank;

use Doctrine\DBAL\Connection;
use Erpify\Backoffice\Bank\Application\Projection\BankCountReadModel;
use Erpify\Backoffice\Bank\Domain\Event\BankCreatedDomainEvent;
use Erpify\Backoffice\Bank\Domain\Event\BankDeletedDomainEvent;
use Erpify\Shared\Event\Application\EventStore;
use Erpify\Shared\Event\Application\ProjectionRunner;
use Erpify\Shared\Tenancy\Infrastructure\ScopedTenantContext;
use Erpify\Shared\Uuid\Domain\Uuid;
use Erpify\Tests\Functional\SeatsAnOrganization;
use Erpify\Tests\Support\Database\OwnerConnection;
use Erpify\Tests\Unit\Backoffice\Bank\Domain\Event\Mother\BankSnapshotMother;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The totals of two organizations whose events are interleaved in one log, folded as they arrive and
 * again from nothing.
 *
 * @internal
 */
#[CoversNothing]
final class BankCountRebuildFunctionalTest extends KernelTestCase
{
    use SeatsAnOrganization;

    private const string PROJECTION = 'bank_count';

    #[DataProvider('provideARebuildGivesEachOrganizationTheTotalItHadCases')]
    #[Test]
    public function aRebuildGivesEachOrganizationTheTotalItHad(bool $isSomebodyInContext): void
    {
        self::bootKernel();
        $connection = $this->service(Connection::class);
        $runner = $this->service(ProjectionRunner::class);
        $connection->beginTransaction();

        try {
            // Other tests leave events of organizations they have since removed.
            OwnerConnection::beside($connection)->executeStatement('DELETE FROM event_store');
            $mine = $this->seatOrganization(Uuid::generate());
            $theirs = $this->seatOrganization(Uuid::generate());
            $deleted = Uuid::generate();

            $this->created($mine);
            $this->created($theirs);
            $this->created($mine, $deleted);
            $this->created($mine);
            $this->deleted($mine, $deleted);

            $context = $this->service(ScopedTenantContext::class);
            $context->enter($isSomebodyInContext ? $mine : null);
            $runner->catchUp(self::PROJECTION);
            $this->assertSame([2, 1], $this->totals($mine, $theirs));

            $context->enter($isSomebodyInContext ? $mine : null);
            $runner->rebuild(self::PROJECTION);
            $this->assertSame([2, 1], $this->totals($mine, $theirs));
            $this->assertSame([0], $this->totals(Uuid::generate()), 'an organization with no banks has none');
        } finally {
            $connection->rollBack();
        }
    }

    /**
     * @return iterable<string, array{bool}>
     */
    public static function provideARebuildGivesEachOrganizationTheTotalItHadCases(): iterable
    {
        yield 'an administrator, or the worker of one event' => [true];
        yield 'a command' => [false];
    }

    private function created(string $organizationId, ?string $bankId = null): void
    {
        $this->service(ScopedTenantContext::class)->enter($organizationId);
        $this->service(EventStore::class)->append(
            (new BankCreatedDomainEvent($bankId ?? Uuid::generate(), BankSnapshotMother::create()))
                ->ofOrganization($organizationId),
        );
    }

    private function deleted(string $organizationId, string $bankId): void
    {
        $this->service(ScopedTenantContext::class)->enter($organizationId);
        $this->service(EventStore::class)->append(
            (new BankDeletedDomainEvent($bankId))->ofOrganization($organizationId),
        );
    }

    /**
     * @return list<int>
     */
    private function totals(string ...$organizationIds): array
    {
        return \array_map(function (string $organizationId): int {
            $this->service(ScopedTenantContext::class)->enter($organizationId);

            return $this->service(BankCountReadModel::class)->total($organizationId);
        }, \array_values($organizationIds));
    }

    /**
     * @template T of object
     *
     * @param class-string<T> $id
     *
     * @return T
     */
    private function service(string $id): object
    {
        $service = self::getContainer()->get($id);
        $this->assertInstanceOf($id, $service);

        return $service;
    }
}
