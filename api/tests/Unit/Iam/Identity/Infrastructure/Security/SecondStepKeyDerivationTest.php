<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Iam\Identity\Infrastructure\Security;

use Erpify\Iam\Identity\Application\PreIdentityTimingFloor;
use Erpify\Iam\Identity\Application\ProveSecondStepAtSignIn;
use Erpify\Iam\Identity\Application\SecondFactorCodeBudget;
use Erpify\Iam\Identity\Application\VerifySecondStep;
use Erpify\Iam\Identity\Domain\TotpAlgorithm;
use Erpify\Iam\Identity\Infrastructure\Security\PasswordHasher;
use Erpify\Iam\Identity\Infrastructure\Security\PasswordHashingTimingFloor;
use Erpify\Iam\Identity\Infrastructure\Security\Rfc6238TotpAlgorithm;
use Erpify\Iam\Identity\Infrastructure\Security\SecondFactorCodeThrottle;
use Erpify\Iam\Identity\Infrastructure\Security\SecondStepLoginGate;
use Erpify\Tests\Unit\Iam\Identity\Infrastructure\Security\Fixtures\PlantedKeyDerivationAdapter;
use Erpify\Tests\Unit\Iam\Identity\Infrastructure\Security\Fixtures\PlantedKeyDerivationGate;
use Erpify\Tests\Unit\Iam\Identity\Infrastructure\Security\Fixtures\PlantedKeyDerivationPort;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ReflectionClass;
use ReflectionNamedType;
use SplFileInfo;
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
 * **An interface is walked through every implementation in `api/src`**, because that is where a carrier would hide:
 * a port named in a constructor says nothing about the adapter the container binds to it. The implementations are
 * found by loading every class under `api/src` and asking it what it implements, so an alias the container picks
 * among several is covered by walking all of them.
 *
 * It sees constructor injection only: a hasher fetched from a locator or built with `new` inside a method is invisible
 * to it, and review owns that direction. A carrier outside the listed types — a vendor class that derives a key under
 * another name — is invisible too.
 *
 * @internal
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects") every key-derivation carrier it refuses is named, which is the
 *                                                   point
 */
#[CoversNothing]
final class SecondStepKeyDerivationTest extends TestCase
{
    private const string SRC = __DIR__ . '/../../../../../../src';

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
        $reached = $this->constructorGraphOf(SecondStepLoginGate::class, $this->implementationsInSource());

        foreach ([ProveSecondStepAtSignIn::class, VerifySecondStep::class, TotpAlgorithm::class] as $expected) {
            $this->assertContains($expected, $reached, 'the walk must reach the second step it judges');
        }

        // Through the ports, to the adapters the container binds: without this the walk stops at an interface.
        foreach ([Rfc6238TotpAlgorithm::class, SecondFactorCodeThrottle::class] as $adapter) {
            $this->assertContains($adapter, $reached, 'the walk must reach the adapters behind the ports it meets');
        }

        $this->assertSame([], \array_values(\array_intersect($reached, self::KEY_DERIVATION_CARRIERS)));
    }

    /**
     * The walker finds a carrier planted behind a port, and finds it only by walking the port's implementation:
     * without this a walker that stopped at every interface would hold the pin above green over a graph that never
     * reached an adapter.
     */
    #[Test]
    public function aCarrierPlantedBehindAPortIsFound(): void
    {
        $implementations = [PlantedKeyDerivationPort::class => [PlantedKeyDerivationAdapter::class]];

        $this->assertContains(
            PasswordHasherInterface::class,
            $this->constructorGraphOf(PlantedKeyDerivationGate::class, $implementations),
        );
        $this->assertNotContains(
            PasswordHasherInterface::class,
            $this->constructorGraphOf(PlantedKeyDerivationGate::class, []),
            'the carrier is reachable only through the port',
        );
    }

    #[Test]
    public function theImplementationIndexReachesThePortsOfTheSecondStep(): void
    {
        $implementations = $this->implementationsInSource();

        $this->assertContains(SecondFactorCodeThrottle::class, $implementations[SecondFactorCodeBudget::class] ?? []);
        $this->assertContains(Rfc6238TotpAlgorithm::class, $implementations[TotpAlgorithm::class] ?? []);
    }

    /**
     * Every type named by a constructor parameter, transitively through the application's own classes, and through
     * each interface's implementations.
     *
     * @param class-string                      $root
     * @param array<string, list<class-string>> $implementations interface => its implementing classes
     *
     * @return list<string>
     */
    private function constructorGraphOf(string $root, array $implementations): array
    {
        $reached = [];
        $pending = [$root];

        while ([] !== $pending) {
            $class = \array_shift($pending);

            foreach ($this->collaboratorsOf($class, $implementations) as $name) {
                if (\in_array($name, $reached, true)) {
                    continue;
                }

                $reached[] = $name;

                if (\str_starts_with($name, 'Erpify\\') && (\class_exists($name) || \interface_exists($name))) {
                    $pending[] = $name;
                }
            }
        }

        return $reached;
    }

    /**
     * @param array<string, list<class-string>> $implementations
     *
     * @return list<string> the constructor's parameter types, or an interface's implementations
     */
    private function collaboratorsOf(string $class, array $implementations): array
    {
        if (\interface_exists($class)) {
            return $implementations[$class] ?? [];
        }

        if (!\class_exists($class)) {
            return [];
        }

        $names = [];

        foreach ((new ReflectionClass($class))->getConstructor()?->getParameters() ?? [] as $parameter) {
            $type = $parameter->getType();

            if ($type instanceof ReflectionNamedType && !$type->isBuiltin()) {
                $names[] = $type->getName();
            }
        }

        return $names;
    }

    /**
     * @return array<string, list<class-string>> every interface an `api/src` class implements => those classes
     */
    private function implementationsInSource(): array
    {
        $root = \realpath(self::SRC);
        $this->assertIsString($root, 'the source tree this test walks has moved');

        $implementations = [];

        /** @var SplFileInfo $file */
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root)) as $file) {
            if (!$file->isFile() || 'php' !== $file->getExtension()) {
                continue;
            }

            $class = 'Erpify\\' . \str_replace('/', '\\', \substr($file->getPathname(), \strlen($root) + 1, -4));

            if (!\class_exists($class)) {
                continue;
            }

            foreach ((new ReflectionClass($class))->getInterfaceNames() as $interface) {
                $implementations[$interface][] = $class;
            }
        }

        $this->assertNotSame([], $implementations, 'the walk found no implementation anywhere in the tree');

        return $implementations;
    }
}
