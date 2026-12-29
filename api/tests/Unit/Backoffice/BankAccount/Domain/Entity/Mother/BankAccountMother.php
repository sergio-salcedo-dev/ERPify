<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Backoffice\BankAccount\Domain\Entity\Mother;

use Erpify\Backoffice\BankAccount\Domain\BankAccountDetails;
use Erpify\Backoffice\BankAccount\Domain\Entity\BankAccount;
use Erpify\Backoffice\BankAccount\Domain\Enum\BankAccountStatus;
use Erpify\Shared\Kernel\Domain\Enum\Currency;
use Erpify\Tests\Double\Tenancy\FixedTenantContext;

final class BankAccountMother
{
    public const string DEFAULT_ID = '33333333-3333-7000-8000-000000000001';

    public const string DEFAULT_BANK_ID = '11111111-1111-7000-8000-000000000001';

    public static function create(
        string $id = self::DEFAULT_ID,
        string $bankId = self::DEFAULT_BANK_ID,
        string $holderName = 'Globex Corporation',
        string $iban = 'DE89370400440532013000',
        ?string $bic = null,
        ?string $alias = null,
        Currency $currency = Currency::EUR,
        BankAccountStatus $status = BankAccountStatus::ACTIVE,
        string $organizationId = FixedTenantContext::ORGANIZATION_ID,
    ): BankAccount {
        $account = BankAccount::create(
            $id,
            $organizationId,
            $bankId,
            new BankAccountDetails($holderName, $iban, $bic, $alias, $currency),
        );
        $account->changeStatus($status);

        return $account;
    }

    /**
     * A created account with every event it recorded already pulled — the creation, plus the status change
     * when a non-`ACTIVE` status was asked for — so a subsequent update/delete test observes exactly one new
     * event.
     */
    public static function drained(
        string $id = self::DEFAULT_ID,
        string $bankId = self::DEFAULT_BANK_ID,
        string $holderName = 'Globex Corporation',
        string $iban = 'DE89370400440532013000',
        ?string $bic = null,
        ?string $alias = null,
        Currency $currency = Currency::EUR,
        BankAccountStatus $status = BankAccountStatus::ACTIVE,
        string $organizationId = FixedTenantContext::ORGANIZATION_ID,
    ): BankAccount {
        $account = self::create($id, $bankId, $holderName, $iban, $bic, $alias, $currency, $status, $organizationId);
        $account->pullDomainEvents();

        return $account;
    }
}
