<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Backoffice\BankAccount;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Erpify\Backoffice\Bank\Domain\Entity\Bank;
use Erpify\Backoffice\BankAccount\Application\EraseBankAccountSubject;
use Erpify\Backoffice\BankAccount\Application\SubjectStanding;
use Erpify\Backoffice\BankAccount\Infrastructure\Persistence\DbalBankAccountHistory;
use Erpify\Shared\Crypto\Application\Keystore;
use Erpify\Shared\Crypto\Domain\DestroyReason;
use Erpify\Shared\Crypto\Domain\EncryptionScopeId;
use Erpify\Shared\Uuid\Domain\Uuid;
use Erpify\Tests\Double\Tenancy\FixedTenantContext;
use Erpify\Tests\Functional\ResolvesContainerServices;
use Erpify\Tests\Functional\SeatsAnOrganization;
use Override;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The erasure run for one organization with the id of another's account: refused as an id it never held, and above all
 * its key, which names no organization, is still there. A destroyed key cannot be brought back.
 *
 * @internal
 */
#[CoversClass(EraseBankAccountSubject::class)]
#[CoversClass(DbalBankAccountHistory::class)]
final class EraseAnotherOrganizationsSubjectFunctionalTest extends KernelTestCase
{
    use PlantsLoggedBankAccounts;
    use ResolvesContainerServices;
    use SeatsAnOrganization;

    private Connection $connection;

    private string $accountId;

    #[Override]
    protected function setUp(): void
    {
        self::bootKernel();
        $em = $this->service(EntityManagerInterface::class);
        $this->connection = $em->getConnection();
        $this->enterOrganization(FixedTenantContext::OTHER_ORGANIZATION_ID);
        $this->connection->beginTransaction();
        $bankId = Uuid::generate();
        $em->persist(Bank::create($bankId, FixedTenantContext::OTHER_ORGANIZATION_ID, 'Theirs', 'THEIRS'));
        $em->flush();

        $this->accountId = Uuid::generate();
        $this->plantLoggedAccount($em, $this->accountId, FixedTenantContext::OTHER_ORGANIZATION_ID, $bankId);
        $em->clear();
        $this->assertSame(1, $this->liveKeys(), 'the premise: it has a key');
    }

    protected function tearDown(): void
    {
        $this->connection->rollBack();
        $this->forgetLoggedAccounts($this->connection);
        parent::tearDown();
    }

    #[Test]
    public function aLiveAccountIsOneItNeverHeld(): void
    {
        $this->assertNothingIsErasedForTheOther();

        $this->enterOrganization(FixedTenantContext::OTHER_ORGANIZATION_ID);
        $this->assertSame(1, $this->connection->fetchOne(
            'SELECT COUNT(*) FROM bank_account WHERE id = :id',
            ['id' => $this->accountId],
        ));
    }

    #[Test]
    public function anAccountThatIsGoneKeepsItsKeyUntilItsOwnOrganizationErasesIt(): void
    {
        $this->connection->executeStatement('DELETE FROM bank_account WHERE id = :id', ['id' => $this->accountId]);

        $this->assertNothingIsErasedForTheOther();

        $this->enterOrganization(FixedTenantContext::OTHER_ORGANIZATION_ID);
        $this->assertTrue($this->service(EraseBankAccountSubject::class)->execute($this->accountId)->keyDestroyed);
        $this->assertSame(0, $this->liveKeys());
    }

    #[Test]
    public function aKeyNoEventAccountsForIsLeftAndReported(): void
    {
        $ownerless = Uuid::generate();
        $this->connection->executeStatement(
            'UPDATE dek_keystore SET encryption_scope_id = :ownerless WHERE encryption_scope_id = :scope',
            ['ownerless' => 'BankAccount:' . $ownerless, 'scope' => $this->scope()],
        );
        $this->accountId = $ownerless;
        $this->enterOrganization();

        $result = $this->service(EraseBankAccountSubject::class)->execute($ownerless);

        $this->assertSame(SubjectStanding::KeyWithoutOwner, $result->standing);
        $this->assertFalse($result->erasedAnything());
        $this->assertSame(1, $this->liveKeys());

        $this->service(Keystore::class)->destroy(EncryptionScopeId::forBankAccount($ownerless), DestroyReason::Erasure);

        $destroyed = $this->service(EraseBankAccountSubject::class)->execute($ownerless);

        $this->assertSame(SubjectStanding::KeyAlreadyDestroyed, $destroyed->standing);
    }

    private function assertNothingIsErasedForTheOther(): void
    {
        $this->enterOrganization();
        $eraser = $this->service(EraseBankAccountSubject::class);
        $result = $eraser->execute($this->accountId);

        $this->assertFalse($result->erasedAnything());
        $this->assertSame(SubjectStanding::NeverHeld, $result->standing);
        $this->assertSame(SubjectStanding::NeverHeld, $eraser->standingOf($this->accountId));
        $this->assertSame(SubjectStanding::NeverHeld, $eraser->standingOf(Uuid::generate()));
        $this->assertSame(1, $this->liveKeys());
        $this->assertSame(0, $this->connection->fetchOne(
            "SELECT COUNT(*) FROM audit_log WHERE action = 'GDPR_SUBJECT_ERASED' "
            . "AND metadata->>'encryption_scope_id' = :scope",
            ['scope' => $this->scope()],
        ));
    }

    private function liveKeys(): mixed
    {
        return $this->connection->fetchOne(
            'SELECT COUNT(*) FROM dek_keystore WHERE encryption_scope_id = :scope AND destroyed_at IS NULL',
            ['scope' => $this->scope()],
        );
    }

    private function scope(): string
    {
        return 'BankAccount:' . $this->accountId;
    }
}
