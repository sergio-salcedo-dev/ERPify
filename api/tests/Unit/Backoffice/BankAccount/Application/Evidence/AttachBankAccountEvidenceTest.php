<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Backoffice\BankAccount\Application\Evidence;

use Erpify\Backoffice\BankAccount\Application\Evidence\AttachBankAccountEvidence;
use Erpify\Backoffice\BankAccount\Application\Evidence\DescribeEvidence;
use Erpify\Backoffice\BankAccount\Application\Evidence\ListedEvidence;
use Erpify\Backoffice\BankAccount\Domain\Entity\BankAccountEvidence;
use Erpify\Backoffice\BankAccount\Domain\Enum\BankAccountEvidenceKind;
use Erpify\Backoffice\BankAccount\Domain\Enum\BankAccountStatus;
use Erpify\Backoffice\BankAccount\Domain\Exception\BankAccountEvidenceAccountClosed;
use Erpify\Backoffice\BankAccount\Domain\Exception\BankAccountEvidenceAlreadyAttached;
use Erpify\Backoffice\BankAccount\Domain\Exception\BankAccountNotFoundException;
use Erpify\Documents\Document\Domain\Exception\DocumentGone;
use Erpify\Shared\Uuid\Domain\Uuid;
use Erpify\Tests\Unit\Backoffice\BankAccount\Application\InMemoryBankAccountRepository;
use Erpify\Tests\Unit\Backoffice\BankAccount\Domain\Entity\Mother\BankAccountMother;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The attach on the account's side: the link it writes, the account it needs, the one account a document may prove,
 * and the ledger override. Which documents are admitted is `AttachBankAccountEvidenceAdmissionTest`.
 *
 * @internal
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects") the use case, its doubles and one exception per refusal
 */
#[CoversClass(AttachBankAccountEvidence::class)]
#[CoversClass(DescribeEvidence::class)]
final class AttachBankAccountEvidenceTest extends TestCase
{
    use AttachesBankAccountEvidence;

    #[Test]
    public function aDocumentFiledUnderItsKindsTermsIsAttachedInsideOneTransaction(): void
    {
        $this->documents->file(self::DOCUMENT_ID);

        $listed = $this->attach()->attach(BankAccountMother::DEFAULT_ID, $this->command());

        $this->assertCount(1, $this->evidence->links);
        $link = $this->evidence->links[0];
        $this->assertSame(BankAccountMother::DEFAULT_ID, $link->bankAccountId());
        $this->assertSame(self::DOCUMENT_ID, $link->documentId());
        $this->assertSame($link->id(), $listed->id);
        $this->assertSame(self::DOCUMENT_ID . '.pdf', $listed->name);
        $this->assertSame('received', $listed->state);
        $this->assertSame(1, $this->transactions->committed);
    }

    #[Test]
    public function anUpperCasedDocumentIdIsTheSameDocument(): void
    {
        $this->documents->file(self::DOCUMENT_ID);

        $this->attach()->attach(
            \strtoupper(BankAccountMother::DEFAULT_ID),
            $this->command(\strtoupper(self::DOCUMENT_ID)),
        );

        $this->assertCount(1, $this->evidence->links);
        $this->assertSame(self::DOCUMENT_ID, $this->evidence->links[0]->documentId());
        $this->assertSame(BankAccountMother::DEFAULT_ID, $this->evidence->links[0]->bankAccountId());
    }

    #[Test]
    public function anUnknownAccountIsNotFoundAndNothingIsWritten(): void
    {
        $this->documents->file(self::DOCUMENT_ID);

        $attach = $this->attachOver(new InMemoryBankAccountRepository());

        $this->assertRefusedWith(
            BankAccountNotFoundException::class,
            fn (): ListedEvidence => $attach->attach(BankAccountMother::DEFAULT_ID, $this->command()),
        );
    }

    #[Test]
    public function aClosedAccountTakesNoNewEvidence(): void
    {
        $this->documents->file(self::DOCUMENT_ID);
        $attach = $this->attachOver(new InMemoryBankAccountRepository(
            BankAccountMother::create(status: BankAccountStatus::CLOSED),
        ));

        $this->assertRefusedWith(
            BankAccountEvidenceAccountClosed::class,
            fn (): ListedEvidence => $attach->attach(BankAccountMother::DEFAULT_ID, $this->command()),
        );
    }

    #[Test]
    public function aDocumentAnotherAccountHoldsIsAConflict(): void
    {
        $this->documents->file(self::DOCUMENT_ID);
        $this->evidence->add(BankAccountEvidence::attach(
            Uuid::generate(),
            '33333333-3333-7000-8000-000000000099',
            self::DOCUMENT_ID,
            BankAccountEvidenceKind::OwnershipCertificate,
        ));

        $this->expectException(BankAccountEvidenceAlreadyAttached::class);

        $this->attach()->attach(BankAccountMother::DEFAULT_ID, $this->command());
    }

    #[Test]
    public function aDocumentTheAccountAlreadyHoldsIsAConflict(): void
    {
        $this->documents->file(self::DOCUMENT_ID);
        $this->attach()->attach(BankAccountMother::DEFAULT_ID, $this->command());

        $this->expectException(BankAccountEvidenceAlreadyAttached::class);

        $this->attach()->attach(BankAccountMother::DEFAULT_ID, $this->command());
    }

    #[Test]
    public function theLedgerOverrideRefusesTheAttachBeforeTheLinkIsWritten(): void
    {
        $this->documents->file(self::DOCUMENT_ID);
        $this->documents->gone = true;

        $this->assertRefusedWith(
            DocumentGone::class,
            fn (): ListedEvidence => $this->attach()->attach(BankAccountMother::DEFAULT_ID, $this->command()),
        );
    }
}
