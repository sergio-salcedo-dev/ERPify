<?php

declare(strict_types=1);

namespace Erpify\Tests\Support;

use RuntimeException;

/**
 * What a line of `api/.tenant-isolation-policy` owes the route it classifies. The registry's header states the
 * verdicts and the clauses; every rule here reads facts the repository states elsewhere, never a list of its own.
 *
 * @internal test support
 */
final class TenantRouteRules
{
    public const string TENANT_SCOPED = 'tenant-scoped';

    public const string IDENTITY_SCOPED = 'identity-scoped';

    public const string ANONYMOUS = 'anonymous';

    public const string PLATFORM = 'platform';

    /** The literal map a searchable repository declares its sorts in, up to its closing bracket. */
    private const string SORT_MAP = '/new SortFieldMap\(\[(.*?)\]\)/s';

    /**
     * @param array<string, TenancyDeclaration> $registry
     * @param array<string, TenantRoute>        $routes
     *
     * @return list<string>
     */
    public static function violations(array $registry, array $routes): array
    {
        $violations = TenancyRegistry::mismatches($registry, \array_keys($routes));

        foreach ($routes as $name => $route) {
            $declaration = $registry[$name] ?? null;

            if (!$declaration instanceof TenancyDeclaration) {
                continue;
            }

            try {
                $found = self::lineViolations($declaration, $route);
            } catch (RuntimeException $malformed) {
                $found = [$malformed->getMessage()];
            }

            foreach ($found as $violation) {
                $violations[] = $name . ': ' . $violation;
            }
        }

        return $violations;
    }

    /**
     * Every sort a searchable repository declares is walked by some collection, and the other way round. Compared
     * as multisets, because two repositories may declare the same sorts and each owes a walk.
     *
     * @param array<string, TenancyDeclaration> $registry
     * @param list<list<string>>                $sortMaps one per `SortFieldMap` of the source
     *
     * @return list<string>
     */
    public static function sortViolations(array $registry, array $sortMaps): array
    {
        $walked = [];

        foreach ($registry as $declaration) {
            foreach (self::probes($declaration) as $probe) {
                if (TenantRouteProbe::COLLECTION === $probe->kind) {
                    $walked[] = self::sorted($probe->sorts);
                }
            }
        }

        $declared = \array_map(self::sorted(...), $sortMaps);
        \sort($walked);
        \sort($declared);

        return $walked === $declared ? [] : [\sprintf(
            'the collections walk the sorts [%s] and the repositories declare [%s].',
            \implode(' | ', $walked),
            \implode(' | ', $declared),
        )];
    }

    /**
     * @param list<string> $sources PHP sources
     *
     * @return list<list<string>> the sorts of each map declared in them
     */
    public static function sortMapsIn(array $sources): array
    {
        $maps = [];

        foreach ($sources as $source) {
            \preg_match_all(self::SORT_MAP, $source, $literals);

            // A map built any other way would leave the universe without a trace.
            if (\substr_count($source, 'new SortFieldMap(') !== \count($literals[1])) {
                throw new RuntimeException('A `SortFieldMap` is not built from a literal list of sorts.');
            }

            foreach ($literals[1] as $literal) {
                \preg_match_all("/'(\\w+)'\\s*=>/", $literal, $names);
                $maps[] = $names[1];
            }
        }

        return $maps;
    }

    /**
     * @return list<TenantRouteProbe> the probes of a `tenant-scoped` line, and the `self` ones of a caller's own
     */
    public static function probes(TenancyDeclaration $declaration): array
    {
        return \in_array($declaration->verdict, [self::TENANT_SCOPED, self::IDENTITY_SCOPED], true)
            ? \array_map(TenantRouteProbe::parse(...), $declaration->clauses)
            : [];
    }

    /**
     * @return list<string>
     */
    private static function lineViolations(TenancyDeclaration $declaration, TenantRoute $route): array
    {
        $violations = match ($declaration->verdict) {
            self::TENANT_SCOPED => self::tenantScoped(self::probes($declaration), $route),
            self::IDENTITY_SCOPED => self::identityScoped(self::probes($declaration), $route),
            self::PLATFORM => 1 === \count($declaration->clauses) ? [] : ['`platform` takes one clause, its reason.'],
            self::ANONYMOUS => [] === $declaration->clauses ? [] : ['`anonymous` takes no clause.'],
            default => [\sprintf('"%s" is not a verdict.', $declaration->verdict)],
        };

        if ((self::ANONYMOUS === $declaration->verdict) !== $route->isPublic) {
            $violations[] = $route->isPublic
                ? 'api/.public-access-exemptions serves it without a session, so its verdict is `anonymous`.'
                : '`anonymous`, but no line of api/.public-access-exemptions admits its path.';
        }

        if ($declaration->isOwed() && self::TENANT_SCOPED !== $declaration->verdict) {
            $violations[] = 'only a `tenant-scoped` route can be owed to a story.';
        }

        return $violations;
    }

    /**
     * @param list<TenantRouteProbe> $probes
     *
     * @return list<string>
     */
    private static function tenantScoped(array $probes, TenantRoute $route): array
    {
        return [
            ...[] === $probes ? ['`tenant-scoped` names no probe, so nothing would hold it.'] : [],
            ...self::disagreements(
                $route->pathParameters,
                self::subjects($probes, TenantRouteProbe::PATH, TenantRouteProbe::FIXED),
            ),
            ...self::bodyViolations($probes, $route),
            ...self::fixedIds($probes),
            ...self::collectionViolations($probes, $route),
            ...\array_any($probes, self::namesTheCaller(...))
                ? ['a route that only ever acts on its caller is `identity-scoped`.'] : [],
        ];
    }

    /**
     * A route that acts on its caller has no way to name anybody else, or refuses everybody else alike.
     *
     * @param list<TenantRouteProbe> $probes
     *
     * @return list<string>
     */
    private static function identityScoped(array $probes, TenantRoute $route): array
    {
        return [
            ...self::disagreements($route->pathParameters, self::subjects($probes, TenantRouteProbe::PATH)),
            ...[] === $route->uuidBodyProperties
                ? [] : ['`identity-scoped`, but its payload names a row by id.'],
            ...\array_all($probes, self::namesTheCaller(...))
                ? [] : ['`identity-scoped` takes only `path <parameter>=self` clauses.'],
        ];
    }

    /**
     * @param list<TenantRouteProbe> $probes
     *
     * @return list<string>
     */
    private static function bodyViolations(array $probes, TenantRoute $route): array
    {
        $violations = [];
        $probed = self::subjects($probes, TenantRouteProbe::BODY);

        foreach (\array_diff($route->uuidBodyProperties, $probed) as $property) {
            $violations[] = \sprintf('its payload names a row by `%s`, which no `body` clause probes.', $property);
        }

        $named = [...$probed, ...self::subjects($probes, TenantRouteProbe::ACCEPTS)];

        // An undocumented payload has nothing to be compared with: its clauses are the only declaration of it.
        foreach ($route->hasUndocumentedBody ? [] : \array_diff($named, $route->bodyProperties) as $property) {
            $violations[] = \sprintf('its payload has no property `%s`.', $property);
        }

        return $violations;
    }

    /**
     * @param list<TenantRouteProbe> $probes
     *
     * @return list<string>
     */
    private static function fixedIds(array $probes): array
    {
        $violations = [];

        foreach (self::subjects($probes, TenantRouteProbe::FIXED) as $parameter) {
            if (1 === \preg_match('/^id$|Id$/', $parameter)) {
                $violations[] = \sprintf('`%s` names a row, so it takes a `path` clause and not `fixed`.', $parameter);
            }
        }

        return $violations;
    }

    /**
     * @param list<TenantRouteProbe> $probes
     *
     * @return list<string>
     */
    private static function collectionViolations(array $probes, TenantRoute $route): array
    {
        $collects = \array_any(
            $probes,
            static fn (TenantRouteProbe $probe): bool => TenantRouteProbe::COLLECTION === $probe->kind,
        );

        return $collects === $route->isPaginated ? [] : [$route->isPaginated
            ? 'it answers pages, so it owes a `collection` clause.'
            : 'it answers no pages, so it has no `collection` to walk.'];
    }

    private static function namesTheCaller(TenantRouteProbe $probe): bool
    {
        return TenantRouteProbe::PATH === $probe->kind && TenantRouteProbe::CALLER === $probe->value;
    }

    /**
     * @param list<TenantRouteProbe> $probes
     *
     * @return list<string>
     */
    private static function subjects(array $probes, string ...$kinds): array
    {
        return \array_values(\array_map(
            static fn (TenantRouteProbe $probe): string => $probe->subject,
            \array_filter(
                $probes,
                static fn (TenantRouteProbe $probe): bool => \in_array($probe->kind, $kinds, true),
            ),
        ));
    }

    /**
     * @param list<string> $parameters
     * @param list<string> $declared
     *
     * @return list<string>
     */
    private static function disagreements(array $parameters, array $declared): array
    {
        return [
            ...\array_map(
                static fn (string $name): string => \sprintf('path parameter `%s` has no clause.', $name),
                \array_values(\array_diff($parameters, $declared)),
            ),
            ...\array_map(
                static fn (string $name): string => \sprintf('it has no path parameter `%s`.', $name),
                \array_values(\array_diff($declared, $parameters)),
            ),
        ];
    }

    /**
     * @param list<string> $names
     */
    private static function sorted(array $names): string
    {
        \sort($names);

        return \implode(',', $names);
    }
}
