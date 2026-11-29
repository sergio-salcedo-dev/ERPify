<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Iam\Identity\Infrastructure\Security;

use Erpify\Iam\Identity\Application\PreIdentityTimingFloor;
use Erpify\Iam\Identity\Application\ProveSecondStepAtSignIn;
use Erpify\Iam\Identity\Application\VerifySecondStep;
use Erpify\Iam\Identity\Domain\TotpAlgorithm;
use Erpify\Iam\Identity\Infrastructure\Security\PasswordHasher;
use Erpify\Iam\Identity\Infrastructure\Security\PasswordHashingTimingFloor;
use Erpify\Iam\Identity\Infrastructure\Security\SecondStepLoginGate;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionNamedType;
use Symfony\Component\PasswordHasher\Hasher\PasswordHasherFactoryInterface;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\PasswordHasher\PasswordHasherInterface;

/**
 * The sign-in's timing invariant, pinned structurally rather than by a clock: every outcome of a sign-in pays exactly
 * the one password verification the firewall makes, because nothing the second step reaches can pay another. The
 * gate's whole constructor graph is walked, and no type in it may be a password hasher or a timing floor — the two
 * things that run a key derivation. Whatever the second step answers (not required, missing, accepted, refused,
 * locked, over budget), the cost it adds is a row lock and an HMAC, never a KDF.
 *
 * It sees constructor injection only: a hasher fetched from a locator or built with `new` inside a method is invisible
 * to it, and review owns that direction.
 *
 * @internal
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects") every key-derivation carrier it refuses is named, which is the
 *                                                   point
 */
#[CoversNothing]
final class SecondStepKeyDerivationTest extends TestCase
{
    private const array KEY_DERIVATION_CARRIERS = [
        PasswordHasher::class,
        PasswordHashingTimingFloor::class,
        PreIdentityTimingFloor::class,
        PasswordHasherFactoryInterface::class,
        PasswordHasherInterface::class,
        UserPasswordHasherInterface::class,
    ];

    #[Test]
    public function nothingTheSecondStepReachesCanRunAKeyDerivation(): void
    {
        $reached = $this->constructorGraphOf(SecondStepLoginGate::class);

        foreach ([ProveSecondStepAtSignIn::class, VerifySecondStep::class, TotpAlgorithm::class] as $expected) {
            $this->assertContains($expected, $reached, 'the walk must reach the second step it judges');
        }

        $this->assertSame([], \array_values(\array_intersect($reached, self::KEY_DERIVATION_CARRIERS)));
    }

    /**
     * Every type named by a constructor parameter, transitively through the application's own concrete classes.
     *
     * @param class-string $root
     *
     * @return list<string>
     */
    private function constructorGraphOf(string $root): array
    {
        $reached = [];
        $pending = [$root];

        while ([] !== $pending) {
            $class = \array_shift($pending);
            $constructor = (new ReflectionClass($class))->getConstructor();

            foreach ($constructor?->getParameters() ?? [] as $parameter) {
                $type = $parameter->getType();

                if (!$type instanceof ReflectionNamedType || $type->isBuiltin()) {
                    continue;
                }

                $name = $type->getName();

                if (\in_array($name, $reached, true)) {
                    continue;
                }

                $reached[] = $name;

                if (\str_starts_with($name, 'Erpify\\') && \class_exists($name)) {
                    $pending[] = $name;
                }
            }
        }

        return $reached;
    }
}
