<?php

declare(strict_types=1);

namespace Erpify\Tests\Support;

use Erpify\Shared\Tenancy\Application\TenantContext;
use Erpify\Shared\Tenancy\Infrastructure\Registry\TenancyDeclaration;
use ReflectionClass;
use ReflectionMethod;
use ReflectionNamedType;
use ReflectionParameter;

/**
 * The rules of `api/.tenant-shared-state` over state and holders handed in, so each direction can be driven red without
 * wiring anything.
 *
 * @internal test support
 */
final class SharedStateRules
{
    public const string PER_ORGANIZATION = 'per-organization';

    public const string SHARED = 'shared';

    /** How a method names the id of an organization it is handed. */
    private const string ORGANIZATION = 'organizationId';

    public const string NOBODY_FOUND = 'no class of the application was found to reach it, so nothing was compared.';

    /**
     * @param array<string, TenancyDeclaration> $declarations
     * @param array<string, list<string>>       $holders      by member, the classes that read or write it
     *
     * @return list<string>
     */
    public static function violations(array $declarations, array $holders): array
    {
        $violations = TenancyRegistryRules::mismatches($declarations, \array_keys($holders));

        foreach ($holders as $key => $whoReachesIt) {
            $declaration = $declarations[$key] ?? null;

            if (null === $declaration) {
                continue;
            }

            foreach (self::ofMember($declaration, $whoReachesIt) as $violation) {
                $violations[] = $key . ': ' . $violation;
            }
        }

        return $violations;
    }

    /**
     * @param class-string $name
     *
     * @return list<string> what the class keeps in the process and not in an object: its static properties and the
     *                      static variables of its methods
     */
    public static function staticsOf(string $name): array
    {
        $class = new ReflectionClass($name);
        $statics = [];

        foreach ($class->getProperties() as $property) {
            if ($property->isStatic() && $property->getDeclaringClass()->getName() === $class->getName()) {
                $statics[] = $class->getName() . '::$' . $property->getName();
            }
        }

        foreach ($class->getMethods() as $method) {
            // The methods of a vendor's trait are the class's own too, and are not this code.
            if ($method->getFileName() !== $class->getFileName()) {
                continue;
            }

            foreach (\array_keys($method->getStaticVariables()) as $variable) {
                $statics[] = $class->getName() . '::' . $method->getName() . '()$' . $variable;
            }
        }

        return $statics;
    }

    /**
     * @param list<string> $holders
     *
     * @return list<string>
     */
    private static function ofMember(TenancyDeclaration $declaration, array $holders): array
    {
        if (!\in_array($declaration->verdict, [self::PER_ORGANIZATION, self::SHARED], true)) {
            return [\sprintf('`%s` is not a verdict of this file.', $declaration->verdict)];
        }

        $violations = [] === $declaration->clauses ? ['say what its key carries.'] : [];
        $isPerOrganization = self::PER_ORGANIZATION === $declaration->verdict;

        if ([] === $holders) {
            $violations[] = self::NOBODY_FOUND;
        }

        foreach ($holders as $holder) {
            if ($isPerOrganization !== self::takesAnOrganization($holder)) {
                $violations[] = $isPerOrganization
                    ? \sprintf('%s takes no organization.', $holder)
                    : \sprintf('%s takes an organization, so say `per-organization`.', $holder);
            }
        }

        return $violations;
    }

    /** Built with the context, or handed the id by whoever calls it: what `CLAUDE.md` says of a key. */
    private static function takesAnOrganization(string $class): bool
    {
        if (!\class_exists($class)) {
            return false;
        }

        $reflection = new ReflectionClass($class);

        return \array_any(
            $reflection->getConstructor()?->getParameters() ?? [],
            static fn (ReflectionParameter $parameter): bool => $parameter->getType() instanceof ReflectionNamedType
                && \is_a($parameter->getType()->getName(), TenantContext::class, true),
        ) || \array_any(
            $reflection->getMethods(),
            static fn (ReflectionMethod $method): bool => \array_any(
                $method->getParameters(),
                static fn (ReflectionParameter $parameter): bool => self::ORGANIZATION === $parameter->getName(),
            ),
        );
    }
}
