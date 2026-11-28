<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Backoffice\BankAccount\Application\Evidence;

use Erpify\Backoffice\BankAccount\Application\Command\AttachBankAccountEvidenceCommand;
use Erpify\Backoffice\BankAccount\Application\Evidence\AttachBankAccountEvidence;
use Erpify\Backoffice\BankAccount\Application\Evidence\DescribeEvidence;
use Erpify\Backoffice\BankAccount\Domain\Enum\BankAccountEvidenceKind;
use Erpify\Tests\Unit\Backoffice\BankAccount\Application\InMemoryBankAccountRepository;
use Erpify\Tests\Unit\Backoffice\BankAccount\Domain\Entity\Mother\BankAccountMother;
use Erpify\Tests\Unit\Shared\Persistence\Double\ImmediateTransactionManager;
use Throwable;

/**
 * The use case over in-memory doubles, shared by the attach tests: one account (the mother's), a fake Documents seam
 * the test files documents into, and a transaction manager that counts commits.
 */
trait AttachesBankAccountEvidence
{
    private const string DOCUMENT_ID = '0197f2b4-2222-7000-8000-000000000001';

    private InMemoryBankAccountEvidenceRepository $evidence;

    private FakeEvidenceDocuments $documents;

    private ImmediateTransactionManager $transactions;

    protected function setUp(): void
    {
        $this->evidence = new InMemoryBankAccountEvidenceRepository();
        $this->documents = new FakeEvidenceDocuments();
        $this->transactions = new ImmediateTransactionManager();
    }

    private function attach(): AttachBankAccountEvidence
    {
        return $this->attachOver(new InMemoryBankAccountRepository(BankAccountMother::create()));
    }

    private function attachOver(InMemoryBankAccountRepository $accounts): AttachBankAccountEvidence
    {
        return new AttachBankAccountEvidence(
            $accounts,
            $this->evidence,
            $this->documents,
            new DescribeEvidence($this->documents),
            $this->transactions,
        );
    }

    private function command(string $documentId = self::DOCUMENT_ID): AttachBankAccountEvidenceCommand
    {
        return new AttachBankAccountEvidenceCommand($documentId, BankAccountEvidenceKind::OwnershipCertificate);
    }

    /**
     * @param class-string<Throwable> $expected
     * @param callable(): mixed       $attempt
     */
    private function assertRefusedWith(string $expected, callable $attempt): void
    {
        $thrown = null;

        try {
            $attempt();
        } catch (Throwable $throwable) {
            $thrown = $throwable;
        }

        $this->assertInstanceOf($expected, $thrown);

        $this->assertSame([], $this->evidence->links, 'nothing is written');
    }
}
