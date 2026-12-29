<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Backoffice\BankAccount\Domain;

use Erpify\Backoffice\BankAccount\Domain\BankAccountDetails;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
#[CoversClass(BankAccountDetails::class)]
final class BankAccountDetailsTest extends TestCase
{
    private const string IBAN = 'DE89370400440532013000';

    #[Test]
    public function twoSpellingsOfOneAccountAreHeldAlike(): void
    {
        $details = new BankAccountDetails('Globex', 'de89 3704 0044 0532 0130 00', 'deut deff xxx');

        $this->assertSame([self::IBAN, 'DEUTDEFFXXX'], [$details->iban, $details->bic]);
    }

    #[Test]
    #[TestWith([null])]
    #[TestWith([''])]
    #[TestWith(['   '])]
    public function aBicOfNothingIsAbsent(?string $bic): void
    {
        $details = new BankAccountDetails('Globex', self::IBAN, $bic);

        $this->assertNull($details->bic);
    }

    #[Test]
    public function theHolderAndTheAliasAreKeptAsTyped(): void
    {
        $details = new BankAccountDetails(' José ', self::IBAN, null, '');

        $this->assertSame([' José ', ''], [$details->holderName, $details->alias]);
    }
}
