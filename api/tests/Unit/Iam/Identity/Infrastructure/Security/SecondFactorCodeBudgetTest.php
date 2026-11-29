<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Iam\Identity\Infrastructure\Security;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;

/**
 * The second-factor code budgets, read from the file the container compiles them from: ten codes per identity in a
 * sliding fifteen minutes, written as literals, in two buckets — the second step's and the enrolment
 * confirmation's. The number is part of the factor's security argument (ADR `two-step-verification.md` D3), so
 * widening it, or moving it behind an environment variable an env file could widen with no diff to review, has to
 * fail a test rather than pass silently.
 *
 * @internal
 */
#[CoversNothing]
final class SecondFactorCodeBudgetTest extends TestCase
{
    private const string RATE_LIMITER = __DIR__ . '/../../../../../../config/packages/rate_limiter.yaml';

    private const string CONFIRM_CONTROLLER = __DIR__
        . '/../../../../../../src/Iam/Identity/Infrastructure/Controller/ConfirmTotpFactorController.php';

    /**
     * The sign-in's code budget and the confirmation's are two buckets with one bound: a session that can reach the
     * confirmation must not be able to spend the code budget the owner's next sign-in needs.
     */
    #[Test]
    #[DataProvider('provideTheBudgetIsTenCodesInASlidingFifteenMinutesWrittenAsLiteralsCases')]
    public function theBudgetIsTenCodesInASlidingFifteenMinutesWrittenAsLiterals(string $name): void
    {
        $limiter = Yaml::parseFile(self::RATE_LIMITER);

        foreach (['framework', 'rate_limiter', $name] as $key) {
            $this->assertIsArray($limiter, $name . ' is declared');
            $limiter = $limiter[$key] ?? null;
        }

        $this->assertIsArray($limiter, $name . ' is declared');
        $this->assertSame('sliding_window', $limiter['policy'] ?? null);
        $this->assertSame(10, $limiter['limit'] ?? null);
        $this->assertSame('15 minutes', $limiter['interval'] ?? null);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideTheBudgetIsTenCodesInASlidingFifteenMinutesWrittenAsLiteralsCases(): iterable
    {
        yield 'the second step' => ['second_factor_code_per_identity'];
        yield 'the enrolment confirmation' => ['second_factor_confirm_per_identity'];
    }

    #[Test]
    public function theConfirmationSpendsItsOwnBucketNeverTheSecondStepsOne(): void
    {
        $controller = (string) \file_get_contents(self::CONFIRM_CONTROLLER);

        $this->assertStringContainsString('SecondFactorConfirmThrottle', $controller);
        $this->assertStringNotContainsString('SecondFactorCodeThrottle', $controller);
    }
}
