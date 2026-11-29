<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Backoffice\BankAccount\Application\Evidence;

use Erpify\Backoffice\BankAccount\Application\Command\MoveBankAccountEvidenceCommand;
use Erpify\Backoffice\BankAccount\Application\Evidence\MoveBankAccountEvidence;
use Erpify\Backoffice\BankAccount\Domain\Entity\BankAccountEvidence;
use Erpify\Backoffice\BankAccount\Domain\Enum\EvidenceKind;
use Erpify\Backoffice\BankAccount\Domain\Exception\BankAccountEvidenceNotFound;
use Erpify\Backoffice\BankAccount\Domain\Exception\BankAccountNotFoundException;
use Erpify\Backoffice\BankAccount\Domain\Exception\EvidenceTargetAccountNotFound;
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
#[CoversClass(MoveBankAccountEvidence::class)]
#[CoversClass(BankAccountEvidenceNotFound::class)]
#[CoversClass(EvidenceTargetAccountNotFound::class)]
final class MoveBankAccountEvidenceTest extends TestCase
{
    private const string LINK = '0196f0a0-0000-7000-8000-00000000a001';

    /** Sorts after {@see BankAccountMother::DEFAULT_ID}, so the lock order is observable. */
    private const string TARGET = 'ffffffff-0000-7000-8000-0000000000bb';

    private const string OTHER_ACCOUNT = '0196f0a0-0000-7000-8000-0000000000cc';

    private const string DOCUMENT = '0196f0a0-0000-7000-8000-00000000d001';

    public function testMovesTheLinkOntoTheTargetLockingBothAccountsInIdOrder(): void
    {
        $link = $this->linkOn(self::TARGET);
        $evidence = new InMemoryBankAccountEvidenceRepository($link);
        $accounts = $this->accounts(BankAccountMother::DEFAULT_ID, self::TARGET);

        $this->useCase($accounts, $evidence)->move(
            \strtoupper(self::TARGET),
            \strtoupper(self::LINK),
            new MoveBankAccountEvidenceCommand(\strtoupper(BankAccountMother::DEFAULT_ID)),
        );

        $this->assertSame(BankAccountMother::DEFAULT_ID, $link->bankAccountId());
        $this->assertSame(self::DOCUMENT, $link->documentId(), 'the document does not change');
        $this->assertSame([$link], $evidence->saved);
        $this->assertSame([], $evidence->removed, 'a move never removes the link');
        $this->assertSame(
            [BankAccountMother::DEFAULT_ID, self::TARGET],
            $accounts->lockedIds,
            'both rows locked in ascending id order, so the source (the greater id) is locked second',
        );
    }

    public function testAMoveOntoTheAccountHoldingItChangesNothing(): void
    {
        $link = $this->linkOn(BankAccountMother::DEFAULT_ID);
        $evidence = new InMemoryBankAccountEvidenceRepository($link);
        $accounts = $this->accounts(BankAccountMother::DEFAULT_ID);

        $this->useCase($accounts, $evidence)->move(
            BankAccountMother::DEFAULT_ID,
            self::LINK,
            new MoveBankAccountEvidenceCommand(\strtoupper(BankAccountMother::DEFAULT_ID)),
        );

        $this->assertSame(BankAccountMother::DEFAULT_ID, $link->bankAccountId());
        $this->assertSame([], $evidence->saved);
        $this->assertSame([BankAccountMother::DEFAULT_ID], $accounts->lockedIds, 'one account, locked once');
    }

    public function testALinkOfAnotherAccountReadsAsAbsent(): void
    {
        $link = $this->linkOn(self::OTHER_ACCOUNT);
        $evidence = new InMemoryBankAccountEvidenceRepository($link);

        try {
            $this->useCase($this->accounts(BankAccountMother::DEFAULT_ID, self::TARGET), $evidence)
                ->move(BankAccountMother::DEFAULT_ID, self::LINK, new MoveBankAccountEvidenceCommand(self::TARGET))
            ;
            $this->fail('Expected BankAccountEvidenceNotFound.');
        } catch (BankAccountEvidenceNotFound $bankAccountEvidenceNotFound) {
            $this->assertSame('bank-account-evidence-not-found', $bankAccountEvidenceNotFound->type());
        }

        $this->assertSame(self::OTHER_ACCOUNT, $link->bankAccountId());
    }

    public function testAnswersNotFoundForAnUnknownRouteAccount(): void
    {
        $this->expectException(BankAccountNotFoundException::class);

        $this->useCase($this->accounts(self::TARGET), new InMemoryBankAccountEvidenceRepository())
            ->move(BankAccountMother::DEFAULT_ID, self::LINK, new MoveBankAccountEvidenceCommand(self::TARGET))
        ;
    }

    public function testTheRouteAccountAnswersFirstWhenBothAreMissingWhicheverSortsFirst(): void
    {
        $this->expectException(BankAccountNotFoundException::class);

        // The target sorts before the route's account, so it is locked first; the route's 404 still wins.
        $this->useCase($this->accounts(self::OTHER_ACCOUNT), new InMemoryBankAccountEvidenceRepository())
            ->move(self::TARGET, self::LINK, new MoveBankAccountEvidenceCommand(BankAccountMother::DEFAULT_ID))
        ;
    }

    public function testAMissingLinkAnswersBeforeAnUnknownTarget(): void
    {
        $this->expectException(BankAccountEvidenceNotFound::class);

        $this->useCase($this->accounts(BankAccountMother::DEFAULT_ID), new InMemoryBankAccountEvidenceRepository())
            ->move(BankAccountMother::DEFAULT_ID, self::LINK, new MoveBankAccountEvidenceCommand(self::TARGET))
        ;
    }

    public function testRefusesAnUnknownTargetAndLeavesTheLinkWhereItWas(): void
    {
        $link = $this->linkOn(BankAccountMother::DEFAULT_ID);

        try {
            $this->useCase($this->accounts(BankAccountMother::DEFAULT_ID), new InMemoryBankAccountEvidenceRepository($link))
                ->move(BankAccountMother::DEFAULT_ID, self::LINK, new MoveBankAccountEvidenceCommand(self::TARGET))
            ;
            $this->fail('Expected EvidenceTargetAccountNotFound.');
        } catch (EvidenceTargetAccountNotFound $evidenceTargetAccountNotFound) {
            $this->assertSame('bank-account-evidence-target-not-found', $evidenceTargetAccountNotFound->type());
        }

        $this->assertSame(BankAccountMother::DEFAULT_ID, $link->bankAccountId());
    }

    public function testRefusesAMalformedIdBeforeOpeningATransaction(): void
    {
        foreach ([[self::LINK, 'not-a-uuid'], ['not-a-uuid', self::TARGET]] as [$linkId, $target]) {
            $transactions = new ImmediateTransactionManager();
            $refused = false;

            try {
                (new MoveBankAccountEvidence(
                    $this->accounts(BankAccountMother::DEFAULT_ID, self::TARGET),
                    new InMemoryBankAccountEvidenceRepository(),
                    $transactions,
                ))->move(BankAccountMother::DEFAULT_ID, $linkId, new MoveBankAccountEvidenceCommand($target));
            } catch (InvalidUuidException) {
                $refused = true;
            }

            $this->assertTrue($refused);
            $this->assertSame(0, $transactions->opened);
        }
    }

    private function linkOn(string $bankAccountId): BankAccountEvidence
    {
        return BankAccountEvidence::attach(self::LINK, $bankAccountId, self::DOCUMENT, EvidenceKind::OwnershipCertificate);
    }

    private function accounts(string ...$existingIds): InMemoryBankAccountRepository
    {
        return new InMemoryBankAccountRepository(BankAccountMother::drained(), 0, \array_values($existingIds));
    }

    private function useCase(
        InMemoryBankAccountRepository $accounts,
        InMemoryBankAccountEvidenceRepository $evidence,
    ): MoveBankAccountEvidence {
        return new MoveBankAccountEvidence($accounts, $evidence, new ImmediateTransactionManager());
    }
}
