<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Backoffice\BankAccount\Domain\Entity;

use Erpify\Backoffice\BankAccount\Domain\BankAccountDetails;
use Erpify\Backoffice\BankAccount\Domain\Entity\BankAccount;
use Erpify\Shared\Audit\Domain\AuditWriteOperation;
use Erpify\Shared\Uuid\Domain\Uuid;
use Erpify\Tests\Double\Tenancy\FixedTenantContext;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
#[CoversClass(BankAccount::class)]
final class BankAccountAuditTest extends TestCase
{
    #[Test]
    public function itMapsEachWriteOperationToASemanticAction(): void
    {
        $account = $this->account(Uuid::generate());

        $this->assertSame('BANK_ACCOUNT_CREATED', $account->auditAction(AuditWriteOperation::CREATED));
        $this->assertSame('BANK_ACCOUNT_UPDATED', $account->auditAction(AuditWriteOperation::UPDATED));
        $this->assertSame('BANK_ACCOUNT_DELETED', $account->auditAction(AuditWriteOperation::DELETED));
    }

    #[Test]
    public function itsAuditResourceIsTheBankAccountById(): void
    {
        $id = Uuid::generate();

        $resource = $this->account($id)->auditResource();

        $this->assertSame('BankAccount', $resource->type);
        $this->assertSame($id, $resource->id);
    }

    #[Test]
    public function theBackOfficeHistoryOfAnAccountFiltersOnThisResourceTypeSpelling(): void
    {
        // pwa/src/context/backoffice/audit/domain/AuditedRecord.ts holds the same string: the filter is an
        // equality, so the two change together or the history of every account reads empty.
        $this->assertSame('BankAccount', $this->account(Uuid::generate())->auditResource()->type);
    }

    private function account(string $id): BankAccount
    {
        return BankAccount::create(
            $id,
            FixedTenantContext::ORGANIZATION_ID,
            Uuid::generate(),
            new BankAccountDetails('Holder', 'ES9121000418450200051332'),
        );
    }
}
