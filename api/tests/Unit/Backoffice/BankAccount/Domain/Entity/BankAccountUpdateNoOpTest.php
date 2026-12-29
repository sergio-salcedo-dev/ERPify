<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Backoffice\BankAccount\Domain\Entity;

use Erpify\Backoffice\BankAccount\Domain\BankAccountDetails;
use Erpify\Backoffice\BankAccount\Domain\Entity\BankAccount;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * Idempotence of the descriptive update. Equality is decided against the state the aggregate would
 * persist, never against the arguments, so spacing, casing and the empty string an API caller may send
 * for an absent BIC do not by themselves constitute a change.
 *
 * Every test moves the clock between storing and editing, which is what makes an `updatedAt` that
 * should not have moved observable: a guard that skips the event but still stamps the timestamp alters
 * the persistable state and would pass a test that only counted events.
 *
 * @internal
 */
#[CoversClass(BankAccount::class)]
final class BankAccountUpdateNoOpTest extends TestCase
{
    use StoredBankAccountFixture;

    private const string BIC = 'DEUTDEFFXXX';

    public function testUpdateWithTheStoredValuesRecordsNothingAndLeavesUpdatedAtUntouched(): void
    {
        $account = $this->storedAccount(bic: self::BIC, alias: 'Treasury');

        $account->update(new BankAccountDetails(self::HOLDER_NAME, self::IBAN, self::BIC, 'Treasury'));

        $this->assertSame('Treasury', $account->getAlias());
        $this->assertNoOp($account);
    }

    public function testUpdateComparesTheCanonicalIbanSoWhitespaceOnlyDifferencesAreANoOp(): void
    {
        $account = $this->storedAccount();

        $account->update(new BankAccountDetails(self::HOLDER_NAME, 'DE89 3704 0044 0532 0130 00'));

        $this->assertSame(self::IBAN, $account->getIban());
        $this->assertNoOp($account);
    }

    public function testUpdateComparesTheCanonicalIbanSoCaseOnlyDifferencesAreANoOp(): void
    {
        $account = $this->storedAccount();

        $account->update(new BankAccountDetails(self::HOLDER_NAME, 'de89370400440532013000'));

        $this->assertSame(self::IBAN, $account->getIban());
        $this->assertNoOp($account);
    }

    public function testUpdateComparesTheCanonicalBicSoCaseOnlyDifferencesAreANoOp(): void
    {
        $account = $this->storedAccount(bic: self::BIC);

        $account->update(new BankAccountDetails(self::HOLDER_NAME, self::IBAN, 'deutdeffxxx'));

        $this->assertSame(self::BIC, $account->getBic());
        $this->assertNoOp($account);
    }

    public function testUpdateTreatsAnEmptyBicAsTheStoredAbsentOneSoItIsANoOp(): void
    {
        $account = $this->storedAccount();

        $account->update(new BankAccountDetails(self::HOLDER_NAME, self::IBAN, ''));

        $this->assertNull($account->getBic());
        $this->assertNoOp($account);
    }

    public function testUpdateTreatsAnEmptyAliasAsDistinctFromTheStoredAbsentOneAndMutates(): void
    {
        // The sibling asymmetry: `bic` canonicalizes '' to null, `alias` is stored raw. Two different
        // persisted states, so the write is a real change and must publish.
        $account = $this->storedAccount();

        $account->update(new BankAccountDetails(self::HOLDER_NAME, self::IBAN, null, ''));

        $this->assertSame('', $account->getAlias());
        $this->assertMutated($account);
    }

    public function testUpdateOfTheHolderNameAloneMutatesBumpsUpdatedAtAndRecordsTheUpdatedEvent(): void
    {
        $account = $this->storedAccount(bic: self::BIC, alias: 'Treasury');

        $account->update(new BankAccountDetails('Globex Renamed', self::IBAN, self::BIC, 'Treasury'));

        $this->assertSame('Globex Renamed', $account->getHolderName());
        $this->assertMutated($account);
    }

    public function testUpdateOfTheIbanAloneMutatesBumpsUpdatedAtAndRecordsTheUpdatedEvent(): void
    {
        $account = $this->storedAccount();

        $account->update(new BankAccountDetails(self::HOLDER_NAME, 'FR1420041010050500013M02606'));

        $this->assertSame('FR1420041010050500013M02606', $account->getIban());
        $this->assertMutated($account);
    }

    public function testUpdateOfTheBicAloneMutatesBumpsUpdatedAtAndRecordsTheUpdatedEvent(): void
    {
        $account = $this->storedAccount(bic: self::BIC);

        $account->update(new BankAccountDetails(self::HOLDER_NAME, self::IBAN, 'BNPAFRPPXXX'));

        $this->assertSame('BNPAFRPPXXX', $account->getBic());
        $this->assertMutated($account);
    }
}
