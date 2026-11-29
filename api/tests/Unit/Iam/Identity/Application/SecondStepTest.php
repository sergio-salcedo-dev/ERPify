<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Iam\Identity\Application;

use Erpify\Iam\Identity\Application\SecondStep;
use Erpify\Iam\Identity\Application\SignInGrant;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The statement a programmatic login carries: whether a code was accepted, about which identity, compared the way the
 * `uuid` column compares — whatever the spelling's case.
 *
 * @internal
 */
#[CoversClass(SecondStep::class)]
#[CoversClass(SignInGrant::class)]
final class SecondStepTest extends TestCase
{
    private const string ID = '0190F500-0000-7000-8000-0000000000AB';

    #[Test]
    public function anAcceptedStatementSaysACodeWasAccepted(): void
    {
        $statement = SecondStep::accepted(self::ID);

        $this->assertTrue($statement->codeAccepted);
        $this->assertSame(\strtolower(self::ID), $statement->userId);
    }

    #[Test]
    public function aNotRequiredStatementSaysNoCodeWasAccepted(): void
    {
        $statement = SecondStep::notRequired(self::ID);

        $this->assertFalse($statement->codeAccepted);
        $this->assertSame(\strtolower(self::ID), $statement->userId);
    }

    #[Test]
    public function aStatementConcernsItsIdentityWhateverTheCaseAndNoOther(): void
    {
        $statement = SecondStep::accepted(self::ID);

        $this->assertTrue($statement->concerns(\strtolower(self::ID)));
        $this->assertTrue($statement->concerns(self::ID));
        $this->assertFalse($statement->concerns('0190f500-0000-7000-8000-0000000000ac'));
    }

    #[Test]
    public function aGrantCarriesTheEmailAndTheStatement(): void
    {
        $statement = SecondStep::notRequired(self::ID);
        $grant = new SignInGrant('owner@erpify.test', $statement);

        $this->assertSame('owner@erpify.test', $grant->email);
        $this->assertSame($statement, $grant->secondStep);
    }
}
