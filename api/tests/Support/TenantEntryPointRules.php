<?php

declare(strict_types=1);

namespace Erpify\Tests\Support;

use Erpify\Shared\Tenancy\Infrastructure\Registry\TenancyDeclaration;

/**
 * The rules of `api/.tenant-entry-points` over entry points handed in, so each direction can be driven red
 * without planting anything in `api/src`.
 *
 * @internal test support
 */
final class TenantEntryPointRules
{
    public const string TENANT_BOUND = 'tenant-bound';

    public const string PLATFORM = 'platform';

    /**
     * How each kind says in the registry what its code says with an option or an attribute.
     */
    private const array DECLARATIONS = [
        TenantEntryPoint::COMMAND => '--organization',
        TenantEntryPoint::HANDLER => 'stamp',
    ];

    /**
     * @param array<string, TenancyDeclaration> $declarations
     * @param array<string, TenantEntryPoint>   $entryPoints
     *
     * @return list<string>
     */
    public static function violations(array $declarations, array $entryPoints): array
    {
        $violations = TenancyRegistryRules::mismatches($declarations, \array_keys($entryPoints));

        foreach ($entryPoints as $key => $entryPoint) {
            $declaration = $declarations[$key] ?? null;

            if (null === $declaration) {
                continue;
            }

            $violation = match ($declaration->verdict) {
                self::TENANT_BOUND => self::ofTenantBound($declaration, $entryPoint),
                self::PLATFORM => self::ofPlatform($declaration, $entryPoint),
                default => \sprintf('unknown verdict "%s".', $declaration->verdict),
            };

            if (null !== $violation) {
                $violations[] = $key . ': ' . $violation;
            }
        }

        return [...$violations, ...self::refusedTicks($entryPoints)];
    }

    /**
     * A tick names no organization, so a scheduled message one of whose handlers acts for one is refused on
     * every run.
     *
     * @param array<string, TenantEntryPoint> $entryPoints
     *
     * @return list<string>
     */
    private static function refusedTicks(array $entryPoints): array
    {
        $violations = [];

        foreach ($entryPoints as $message => $scheduled) {
            if (TenantEntryPoint::SCHEDULED !== $scheduled->kind) {
                continue;
            }

            foreach ($entryPoints as $handler => $entryPoint) {
                if ($entryPoint->declaresTenant && self::reaches($message, $entryPoint->handles)) {
                    $violations[] = \sprintf('%s: a tick that %s, which acts for one, refuses.', $message, $handler);
                }
            }
        }

        return $violations;
    }

    /**
     * @param list<string> $handled
     */
    private static function reaches(string $message, array $handled): bool
    {
        return \array_any(
            $handled,
            static fn (string $class): bool => $message === $class || \is_a($message, $class, true),
        );
    }

    private static function ofTenantBound(TenancyDeclaration $declaration, TenantEntryPoint $entryPoint): ?string
    {
        $expected = self::DECLARATIONS[$entryPoint->kind] ?? null;

        if (null === $expected) {
            return 'a tick carries no organization, so a schedule message is `platform`.';
        }

        if ([] === $declaration->clauses) {
            return match (true) {
                $entryPoint->declaresTenant => \sprintf('its code says so; the line must say `%s`.', $expected),
                !$declaration->isOwed() => \sprintf('say how it gets its tenant (`%s`) or who owes it.', $expected),
                default => null,
            };
        }

        if ([$expected] !== $declaration->clauses) {
            return \sprintf('a %s is `tenant-bound :: %s`.', $entryPoint->kind, $expected);
        }

        return $entryPoint->declaresTenant ? null : \sprintf('the line says `%s` and its code does not.', $expected);
    }

    private static function ofPlatform(TenancyDeclaration $declaration, TenantEntryPoint $entryPoint): ?string
    {
        return match (true) {
            [] === $declaration->clauses => '`platform` needs its reason.',
            $entryPoint->declaresTenant => 'its code declares that it acts for one organization.',
            default => null,
        };
    }
}
