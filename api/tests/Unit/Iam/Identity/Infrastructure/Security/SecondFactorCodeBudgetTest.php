<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Iam\Identity\Infrastructure\Security;

use Erpify\Iam\Identity\Infrastructure\Controller\ConfirmTotpFactorController;
use Erpify\Iam\Identity\Infrastructure\Controller\DisableTotpFactorController;
use Erpify\Iam\Identity\Infrastructure\Security\SecondFactorCodeThrottle;
use Erpify\Iam\Identity\Infrastructure\Security\SecondFactorConfirmThrottle;
use Erpify\Iam\Identity\Infrastructure\Security\SecondFactorDisableThrottle;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionNamedType;
use ReflectionParameter;
use Symfony\Component\Yaml\Yaml;

/**
 * The second-factor code budgets, read from the file the container compiles them from: ten codes per identity in a
 * sliding fifteen minutes, written as literals, in three buckets — the second step's, the enrolment confirmation's
 * and the disable's. The number is part of the factor's security argument (ADR `two-step-verification.md` D3), so
 * widening it, or moving it behind an environment variable an env file could widen with no diff to review, has to
 * fail a test rather than pass silently.
 *
 * @internal
 */
#[CoversNothing]
final class SecondFactorCodeBudgetTest extends TestCase
{
    private const string RATE_LIMITER = __DIR__ . '/../../../../../../config/packages/rate_limiter.yaml';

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
        yield 'the disable' => ['second_factor_disable_per_identity'];
    }

    #[Test]
    public function theConfirmationSpendsItsOwnBucketNeverTheSecondStepsOne(): void
    {
        $types = $this->constructorTypesOf(ConfirmTotpFactorController::class);

        $this->assertContains(SecondFactorConfirmThrottle::class, $types);
        $this->assertNotContains(SecondFactorCodeThrottle::class, $types);
    }

    #[Test]
    public function theDisableSpendsItsOwnBucketNeverTheSecondStepsOne(): void
    {
        $types = $this->constructorTypesOf(DisableTotpFactorController::class);

        $this->assertContains(SecondFactorDisableThrottle::class, $types);
        $this->assertNotContains(SecondFactorCodeThrottle::class, $types);
        $this->assertNotContains(SecondFactorConfirmThrottle::class, $types);
    }

    /**
     * @param class-string $class
     *
     * @return list<string>
     */
    private function constructorTypesOf(string $class): array
    {
        return \array_map(
            static function (ReflectionParameter $parameter): string {
                $type = $parameter->getType();

                return $type instanceof ReflectionNamedType ? $type->getName() : '';
            },
            (new ReflectionClass($class))->getConstructor()?->getParameters() ?? [],
        );
    }
}
