<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Backoffice\BankAccount\Infrastructure\Cli;

use Erpify\Backoffice\BankAccount\Application\BankAccountHistory;
use Erpify\Backoffice\BankAccount\Application\EraseBankAccountSubject;
use Erpify\Backoffice\BankAccount\Application\Evidence\LiveEvidenceGuard;
use Erpify\Backoffice\BankAccount\Domain\Entity\BankAccountEvidence;
use Erpify\Backoffice\BankAccount\Domain\Enum\EvidenceKind;
use Erpify\Backoffice\BankAccount\Domain\Repository\BankAccountRepository;
use Erpify\Backoffice\BankAccount\Infrastructure\Cli\EraseBankAccountSubjectCommand;
use Erpify\Documents\Document\Domain\DocumentState;
use Erpify\Shared\Audit\Application\AuditLogger;
use Erpify\Shared\Crypto\Application\Keystore;
use Erpify\Shared\Crypto\Domain\KeyState;
use Erpify\Shared\Tenancy\Infrastructure\Console\OrganizationOption;
use Erpify\Tests\Double\Tenancy\FixedTenantContext;
use Erpify\Tests\Unit\Backoffice\BankAccount\Application\EvidenceDocumentsDouble;
use Erpify\Tests\Unit\Backoffice\BankAccount\Application\InMemoryBankAccountEvidenceRepository;
use Erpify\Tests\Unit\Backoffice\BankAccount\Domain\Entity\Mother\BankAccountMother;
use Erpify\Tests\Unit\Shared\Persistence\Double\ImmediateTransactionManager;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * What the erasure does once it is allowed to run. Whether the operator was asked at all is
 * {@see EraseBankAccountSubjectCommandConfirmationTest}.
 *
 * @internal
 *
 * @SuppressWarnings("PHPMD.TooManyPublicMethods") one test per outcome of the erasure
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects") the command, its use case and the doubles of every collaborator
 */
#[CoversClass(EraseBankAccountSubjectCommand::class)]
final class EraseBankAccountSubjectCommandTest extends TestCase
{
    private const string ACCOUNT_ID = '0197f2b4-0000-7000-8000-000000000000';

    private const string BANK_ID = '0197f2b4-1111-7000-8000-000000000001';

    private const string LINK_ID = '0197f2b4-2222-7000-8000-000000000002';

    private const string DOCUMENT_ID = '0197f2b4-3333-7000-8000-000000000003';

    #[Test]
    public function itRejectsANonUuidArgument(): void
    {
        $tester = $this->tester($this->inertEraser());

        $tester->execute(['bank-account-id' => 'not-a-uuid']);

        $this->assertSame(Command::INVALID, $tester->getStatusCode());
    }

    #[Test]
    public function itErasesTheSubjectOnConfirmation(): void
    {
        $repository = $this->createStub(BankAccountRepository::class);
        $repository->method('findByIdForUpdate')->willReturn(
            BankAccountMother::create(id: self::ACCOUNT_ID, bankId: self::BANK_ID),
        );
        $keystore = $this->createStub(Keystore::class);
        $keystore->method('lockState')->willReturn(KeyState::Live);
        $keystore->method('destroy')->willReturn(true);

        $tester = $this->tester($this->eraser($repository, $keystore));
        $tester->execute(['bank-account-id' => self::ACCOUNT_ID, '--force' => true]);

        $this->assertSame(Command::SUCCESS, $tester->getStatusCode());
        $this->assertStringContainsString('Erased subject', $tester->getDisplay());
    }

    #[Test]
    public function itReportsNothingToEraseForAnAlreadyErasedSubject(): void
    {
        // Its events name the organization, and neither its row nor its key is left.
        $tester = $this->tester($this->inertEraser());

        $tester->execute(['bank-account-id' => self::ACCOUNT_ID, '--force' => true]);

        $this->assertSame(Command::SUCCESS, $tester->getStatusCode());
        $this->assertStringContainsString('Nothing to erase', $tester->getDisplay());
    }

    /**
     * @param array<string, bool> $mode
     */
    #[Test]
    #[TestWith([['--force' => true]])]
    #[TestWith([['--dry-run' => true]])]
    public function anotherOrganizationsSubjectAndOneThatNeverExistedAreRefusedAlike(array $mode): void
    {
        $theirs = $this->tester($this->eraserNeverDestroying(
            KeyState::Live,
            FixedTenantContext::OTHER_ORGANIZATION_ID,
        ));
        $theirs->execute(['bank-account-id' => self::ACCOUNT_ID, ...$mode]);
        $none = $this->tester($this->eraserNeverDestroying(KeyState::Absent, null));
        $none->execute(['bank-account-id' => self::ACCOUNT_ID, ...$mode]);

        $this->assertSame(Command::INVALID, $theirs->getStatusCode());
        $this->assertSame(Command::INVALID, $none->getStatusCode());
        $this->assertStringContainsString('never held', $none->getDisplay());
        $this->assertSame($none->getDisplay(), $theirs->getDisplay());
    }

    /**
     * @param array<string, bool> $mode
     */
    #[Test]
    #[TestWith([['--force' => true]])]
    #[TestWith([['--dry-run' => true]])]
    public function aKeyNoEventAccountsForIsAFailureThatSaysSo(array $mode): void
    {
        $tester = $this->tester($this->eraserNeverDestroying(KeyState::Live, null));

        $tester->execute(['bank-account-id' => self::ACCOUNT_ID, ...$mode]);

        $this->assertSame(Command::FAILURE, $tester->getStatusCode());
        $this->assertStringContainsString('no known owner', $tester->getDisplay());
    }

    /**
     * @param array<string, bool> $mode
     */
    #[Test]
    #[TestWith([['--force' => true]])]
    #[TestWith([['--dry-run' => true]])]
    public function aKeyAlreadyDestroyedIsDoneWithoutClaimingWhoHeldIt(array $mode): void
    {
        $tester = $this->tester($this->eraserNeverDestroying(KeyState::Tombstoned, null));

        $tester->execute(['bank-account-id' => self::ACCOUNT_ID, ...$mode]);

        $this->assertSame(Command::SUCCESS, $tester->getStatusCode());
        $this->assertStringContainsString('already destroyed', $tester->getDisplay());
        $this->assertStringNotContainsString('the organization held', $tester->getDisplay());
    }

    #[Test]
    public function aDryRunSaysWhetherThereIsAnythingLeft(): void
    {
        $left = $this->tester($this->eraserNeverDestroying(KeyState::Live, FixedTenantContext::ORGANIZATION_ID));
        $left->execute(['bank-account-id' => self::ACCOUNT_ID, '--dry-run' => true]);
        $finished = $this->tester(
            $this->eraserNeverDestroying(KeyState::Tombstoned, FixedTenantContext::ORGANIZATION_ID),
        );
        $finished->execute(['bank-account-id' => self::ACCOUNT_ID, '--dry-run' => true]);

        $this->assertSame(Command::SUCCESS, $left->getStatusCode());
        $this->assertStringContainsString('There is something to erase', $left->getDisplay());
        $this->assertSame(Command::SUCCESS, $finished->getStatusCode());
        $this->assertStringContainsString('Nothing to erase', $finished->getDisplay());
    }

    #[Test]
    public function aDryRunThatCannotReadFails(): void
    {
        $keystore = $this->createStub(Keystore::class);
        $keystore->method('lockState')->willThrowException(new RuntimeException('crypto backend down'));

        $tester = $this->tester($this->eraser($this->createStub(BankAccountRepository::class), $keystore));
        $tester->execute(['bank-account-id' => self::ACCOUNT_ID, '--dry-run' => true]);

        $this->assertSame(Command::FAILURE, $tester->getStatusCode());
    }

    #[Test]
    public function itSaysWhichOrganizationItActsFor(): void
    {
        $tester = $this->tester($this->inertEraser());

        $tester->execute(['bank-account-id' => self::ACCOUNT_ID, '--force' => true]);

        $this->assertStringContainsString(
            'Organization: ' . FixedTenantContext::ORGANIZATION_ID,
            $tester->getDisplay(),
        );
    }

    #[Test]
    public function itDeclaresTheOrganizationItActsFor(): void
    {
        $command = new EraseBankAccountSubjectCommand($this->inertEraser(), new FixedTenantContext());

        $this->assertTrue($command->getDefinition()->hasOption(OrganizationOption::NAME));
    }

    #[Test]
    public function itReportsFailureWhenTheErasureThrows(): void
    {
        $keystore = $this->createStub(Keystore::class);
        $keystore->method('lockState')->willReturn(KeyState::Live);
        $keystore->method('destroy')->willThrowException(new RuntimeException('crypto backend down'));

        $tester = $this->tester($this->eraser($this->createStub(BankAccountRepository::class), $keystore));
        $tester->execute(['bank-account-id' => self::ACCOUNT_ID, '--force' => true]);

        $this->assertSame(Command::FAILURE, $tester->getStatusCode());
        $this->assertStringContainsString('Erasure failed', $tester->getDisplay());
    }

    #[Test]
    public function itRefusesWhileTheAccountHoldsLiveEvidenceAndDestroysNothing(): void
    {
        $repository = $this->createMock(BankAccountRepository::class);
        $repository->method('findByIdForUpdate')->willReturn(
            BankAccountMother::create(id: self::ACCOUNT_ID, bankId: self::BANK_ID),
        );
        $repository->expects($this->never())->method('remove');
        $keystore = $this->createMock(Keystore::class);
        $keystore->method('lockState')->willReturn(KeyState::Live);
        $keystore->expects($this->never())->method('destroy');
        $evidence = new InMemoryBankAccountEvidenceRepository(BankAccountEvidence::attach(
            self::LINK_ID,
            FixedTenantContext::ORGANIZATION_ID,
            self::ACCOUNT_ID,
            self::DOCUMENT_ID,
            EvidenceKind::OwnershipCertificate,
        ));
        $documents = (new EvidenceDocumentsDouble())->withDocument(self::DOCUMENT_ID, DocumentState::Ready);

        $tester = $this->tester($this->eraser($repository, $keystore, $evidence, $documents));
        $tester->execute(['bank-account-id' => self::ACCOUNT_ID, '--force' => true]);

        $this->assertSame(Command::FAILURE, $tester->getStatusCode());
        $this->assertStringContainsString('Erasure failed', $tester->getDisplay());
        $this->assertStringContainsString('not erased', $tester->getDisplay());
    }

    private function tester(EraseBankAccountSubject $eraser): CommandTester
    {
        return new CommandTester(new EraseBankAccountSubjectCommand($eraser, new FixedTenantContext()));
    }

    private function inertEraser(): EraseBankAccountSubject
    {
        $keystore = $this->createStub(Keystore::class);
        $keystore->method('lockState')->willReturn(KeyState::Absent);

        return $this->eraser($this->createStub(BankAccountRepository::class), $keystore);
    }

    private function eraserNeverDestroying(KeyState $key, ?string $organizationOfTheEvents): EraseBankAccountSubject
    {
        $keystore = $this->createMock(Keystore::class);
        $keystore->method('lockState')->willReturn($key);
        $keystore->expects($this->never())->method('destroy');
        $history = $this->createStub(BankAccountHistory::class);
        $history->method('organizationOf')->willReturn($organizationOfTheEvents);

        return $this->eraser($this->createStub(BankAccountRepository::class), $keystore, history: $history);
    }

    private function eraser(
        BankAccountRepository $repository,
        Keystore $keystore,
        InMemoryBankAccountEvidenceRepository $evidence = new InMemoryBankAccountEvidenceRepository(),
        EvidenceDocumentsDouble $documents = new EvidenceDocumentsDouble(),
        ?BankAccountHistory $history = null,
    ): EraseBankAccountSubject {
        if (!$history instanceof BankAccountHistory) {
            $history = $this->createStub(BankAccountHistory::class);
            $history->method('organizationOf')->willReturn(FixedTenantContext::ORGANIZATION_ID);
        }

        return new EraseBankAccountSubject(
            $repository,
            new LiveEvidenceGuard($evidence, $documents->seam()),
            $history,
            $keystore,
            $this->createStub(AuditLogger::class),
            new ImmediateTransactionManager(),
            new FixedTenantContext(),
        );
    }
}
