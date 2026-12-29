<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Backoffice\BankAccount\Domain\Entity;

use Erpify\Backoffice\BankAccount\Domain\BankAccountDetails;
use Erpify\Backoffice\BankAccount\Domain\Entity\BankAccount;
use Erpify\Backoffice\BankAccount\Domain\Enum\BankAccountStatus;
use Erpify\Backoffice\BankAccount\Domain\Event\BankAccountCreatedDomainEvent;
use Erpify\Shared\Event\Domain\DomainEvent;
use Erpify\Shared\Event\Domain\OrganizationDomainEvent;
use Erpify\Shared\Uuid\Domain\InvalidUuidException;
use Erpify\Tests\Double\Tenancy\FixedTenantContext;
use Erpify\Tests\Unit\Backoffice\BankAccount\Domain\Entity\Mother\BankAccountMother;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
#[CoversClass(BankAccount::class)]
final class BankAccountTest extends TestCase
{
    public function testCreateReferencesTheBankByIdentityWithoutABankObject(): void
    {
        $account = BankAccountMother::create();

        $this->assertSame(BankAccountMother::DEFAULT_BANK_ID, $account->getBankId());
    }

    public function testCreateRecordsCreatedEventWhoseAggregateIdEqualsTheEntityId(): void
    {
        $account = BankAccountMother::create();

        $events = $account->pullDomainEvents();
        $this->assertCount(1, $events);
        $this->assertInstanceOf(BankAccountCreatedDomainEvent::class, $events[0]);
        $this->assertSame(BankAccountMother::DEFAULT_ID, $events[0]->aggregateId());
        $this->assertSame(BankAccountMother::DEFAULT_BANK_ID, $events[0]->bankId());
    }

    public function testAnAccountAndEveryEventItRecordsAreOfOneOrganization(): void
    {
        $account = BankAccountMother::create(
            status: BankAccountStatus::CLOSED,
            organizationId: FixedTenantContext::OTHER_ORGANIZATION_ID,
        );
        $account->update(new BankAccountDetails('Renamed', 'DE89370400440532013000'));
        $account->delete();

        $this->assertSame(FixedTenantContext::OTHER_ORGANIZATION_ID, $account->getOrganizationId());
        $this->assertSame(
            \array_fill(0, 4, FixedTenantContext::OTHER_ORGANIZATION_ID),
            \array_map(
                static fn (DomainEvent $event): ?string => $event instanceof OrganizationDomainEvent
                    ? $event->organizationId()
                    : null,
                $account->pullDomainEvents(),
            ),
        );
    }

    public function testCreateCanonicalizesIbanToUppercaseWithoutWhitespace(): void
    {
        $account = BankAccountMother::create(iban: 'de89 3704 0044 0532 0130 00');

        $this->assertSame('DE89370400440532013000', $account->getIban());
    }

    public function testCreateAndUpdateFoldTheHolderNameIntoItsSearchTwinKeepingTheDisplayAsTyped(): void
    {
        $account = BankAccountMother::create(holderName: '  José Muñoz Ibáñez ');

        $this->assertSame('  José Muñoz Ibáñez ', $account->getHolderName());
        $this->assertSame('jose munoz ibanez', $account->getHolderNameNormalized());

        $account->update(new BankAccountDetails('Strauß Ångström', 'DE89370400440532013000'));

        $this->assertSame('Strauß Ångström', $account->getHolderName());
        $this->assertSame('strauss angstrom', $account->getHolderNameNormalized());
    }

    public function testCreateUppercasesBic(): void
    {
        $account = BankAccountMother::create(bic: 'deutdeffxxx');

        $this->assertSame('DEUTDEFFXXX', $account->getBic());
    }

    public function testCreateDefaultsToActiveStatus(): void
    {
        $account = BankAccountMother::create();

        $this->assertSame(BankAccountStatus::ACTIVE, $account->getStatus());
    }

    #[TestWith(['not-a-uuid', FixedTenantContext::ORGANIZATION_ID])]
    #[TestWith([BankAccountMother::DEFAULT_BANK_ID, 'not-a-uuid'])]
    public function testCreateRejectsAMalformedBankOrOrganizationId(string $bankId, string $organizationId): void
    {
        $this->expectException(InvalidUuidException::class);

        BankAccountMother::create(bankId: $bankId, organizationId: $organizationId);
    }

    public function testGetHolderNameReturnsTheHolder(): void
    {
        $account = BankAccountMother::create(holderName: 'Globex Corporation');

        $this->assertSame('Globex Corporation', $account->getHolderName());
    }

    public function testGetAliasReturnsTheAliasWhenProvidedAndNullWhenAbsent(): void
    {
        $this->assertSame('Treasury', BankAccountMother::create(alias: 'Treasury')->getAlias());
        $this->assertNull(BankAccountMother::create()->getAlias());
    }
}
