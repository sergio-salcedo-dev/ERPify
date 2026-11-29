<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Backoffice\BankAccount\Application\Evidence;

use Erpify\Backoffice\BankAccount\Application\Evidence\DetachBankAccountEvidence;
use Erpify\Backoffice\BankAccount\Domain\Entity\BankAccountEvidence;
use Erpify\Backoffice\BankAccount\Domain\Enum\EvidenceKind;
use Erpify\Backoffice\BankAccount\Domain\Exception\BankAccountEvidenceNotFound;
use Erpify\Backoffice\BankAccount\Domain\Exception\BankAccountNotFoundException;
use Erpify\Shared\Uuid\Domain\InvalidUuidException;
use Erpify\Tests\Unit\Backoffice\BankAccount\Application\InMemoryBankAccountEvidenceRepository;
use Erpify\Tests\Unit\Backoffice\BankAccount\Application\InMemoryBankAccountRepository;
use Erpify\Tests\Unit\Backoffice\BankAccount\Domain\Entity\Mother\BankAccountMother;
use Erpify\Tests\Unit\Shared\Persistence\Double\ImmediateTransactionManager;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
#[CoversClass(DetachBankAccountEvidence::class)]
#[CoversClass(BankAccountEvidenceNotFound::class)]
final class DetachBankAccountEvidenceTest extends TestCase
{
    private const string LINK = '0196f0a0-0000-7000-8000-00000000a001';

    private const string OTHER_ACCOUNT = '0196f0a0-0000-7000-8000-0000000000bb';

    private const string DOCUMENT = '0196f0a0-0000-7000-8000-00000000d001';

    public function testRemovesTheLinkOfThisAccount(): void
    {
        $link = BankAccountEvidence::attach(
            self::LINK,
            BankAccountMother::DEFAULT_ID,
            self::DOCUMENT,
            EvidenceKind::OwnershipCertificate,
        );
        $evidence = new InMemoryBankAccountEvidenceRepository($link);

        $accounts = new InMemoryBankAccountRepository(BankAccountMother::drained());
        $this->useCase($accounts, $evidence)
            ->detach(BankAccountMother::DEFAULT_ID, \strtoupper(self::LINK))
        ;

        $this->assertSame(
            [BankAccountMother::DEFAULT_ID],
            $accounts->lockedIds,
            'the account row lock the attach and the erasure take is held across the removal',
        );
        $this->assertSame([$link], $evidence->removed);
        $this->assertSame([], $evidence->links);
    }

    public function testALinkOfAnotherAccountReadsAsAbsent(): void
    {
        $link = BankAccountEvidence::attach(
            self::LINK,
            self::OTHER_ACCOUNT,
            self::DOCUMENT,
            EvidenceKind::OwnershipCertificate,
        );
        $evidence = new InMemoryBankAccountEvidenceRepository($link);

        try {
            $this->useCase(new InMemoryBankAccountRepository(BankAccountMother::drained()), $evidence)
                ->detach(BankAccountMother::DEFAULT_ID, self::LINK)
            ;
            $this->fail('Expected BankAccountEvidenceNotFound.');
        } catch (BankAccountEvidenceNotFound $bankAccountEvidenceNotFound) {
            $this->assertSame('bank-account-evidence-not-found', $bankAccountEvidenceNotFound->type());
        }

        $this->assertSame([], $evidence->removed);
    }

    public function testAnswersNotFoundForAnUnknownAccount(): void
    {
        $this->expectException(BankAccountNotFoundException::class);

        $this->useCase(new InMemoryBankAccountRepository(), new InMemoryBankAccountEvidenceRepository())
            ->detach(BankAccountMother::DEFAULT_ID, self::LINK)
        ;
    }

    public function testRefusesAMalformedLinkIdBeforeOpeningATransaction(): void
    {
        $transactions = new ImmediateTransactionManager();
        $refused = false;

        try {
            (new DetachBankAccountEvidence(
                new InMemoryBankAccountRepository(BankAccountMother::drained()),
                new InMemoryBankAccountEvidenceRepository(),
                $transactions,
            ))->detach(BankAccountMother::DEFAULT_ID, 'not-a-uuid');
        } catch (InvalidUuidException) {
            $refused = true;
        }

        $this->assertTrue($refused);
        $this->assertSame(0, $transactions->opened);
    }

    private function useCase(
        InMemoryBankAccountRepository $accounts,
        InMemoryBankAccountEvidenceRepository $evidence,
    ): DetachBankAccountEvidence {
        return new DetachBankAccountEvidence($accounts, $evidence, new ImmediateTransactionManager());
    }
}
