<?php

declare(strict_types=1);

namespace Erpify\Tests\Support;

use Erpify\Shared\Tenancy\Infrastructure\Registry\TenancyDeclaration;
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

    private const array OF_A_LISTING = [
        TenantRouteProbe::COLLECTION,
        TenantRouteProbe::COUNT,
        TenantRouteProbe::CURSOR,
    ];

    /**
     * @param array<string, TenancyDeclaration> $registry
     * @param array<string, TenantRoute>        $routes
     *
     * @return list<string>
     */
    public static function violations(array $registry, array $routes): array
    {
        $violations = TenancyRegistryRules::mismatches($registry, \array_keys($routes));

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
     * @param array<string, TenancyDeclaration> $registry
     * @param list<string>                      $storyIds
     *
     * @return list<string> one line per clause owed to a story that does not exist
     */
    public static function owedToNobody(array $registry, array $storyIds): array
    {
        $violations = [];

        foreach ($registry as $name => $declaration) {
            foreach (self::probes($declaration) as $probe) {
                if ($probe->isOwed() && !\in_array($probe->owedTo, $storyIds, true)) {
                    $violations[] = \sprintf('%s: `%s` is owed to no story.', $name, $probe);
                }
            }
        }

        return $violations;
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

        if ($declaration->isOwed()) {
            $violations[] = 'here a story owes a clause (`<clause> until mt-<n>`) and never the whole line.';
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
            ...self::repeated($probes),
            ...self::bodyViolations($probes, $route),
            ...self::queryViolations($probes, $route),
            ...self::fixedIds($probes),
            ...self::collectionViolations($probes, $route),
            ...\array_any($probes, self::namesTheCaller(...))
                ? ['a route that only ever acts on its caller is `identity-scoped`.'] : [],
        ];
    }

    /**
     * A route that acts on its caller has no way to name anybody else or what is theirs, or refuses it all alike.
     *
     * @param list<TenantRouteProbe> $probes
     *
     * @return list<string>
     */
    private static function identityScoped(array $probes, TenantRoute $route): array
    {
        return [
            ...self::disagreements($route->pathParameters, self::subjects($probes, TenantRouteProbe::PATH)),
            ...self::repeated($probes),
            ...self::bodyViolations($probes, $route),
            ...[] === $route->uuidQueryParameters ? [] : ['`identity-scoped`, but its query names a row by id.'],
            ...\array_any($probes, static fn (TenantRouteProbe $probe): bool => $probe->isOwed())
                ? ['only a `tenant-scoped` route can be owed to a story.'] : [],
            ...\array_all($probes, static fn (TenantRouteProbe $probe): bool => self::namesTheCaller($probe)
                || TenantRouteProbe::BODY === $probe->kind)
                ? [] : ['`identity-scoped` takes only `path <parameter>=self` and `body` clauses.'],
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
    private static function queryViolations(array $probes, TenantRoute $route): array
    {
        $probed = self::subjects($probes, TenantRouteProbe::QUERY);

        return [
            ...\array_map(
                static fn (string $name): string => \sprintf('its `%s` names a row and no `query` clause does.', $name),
                \array_values(\array_diff($route->uuidQueryParameters, $probed)),
            ),
            ...\array_map(
                static fn (string $name): string => \sprintf('it reads no id called `%s` from the query.', $name),
                \array_values(\array_diff($probed, $route->uuidQueryParameters)),
            ),
        ];
    }

    /**
     * Two clauses over one parameter would send one value twice and judge the other as if it had been sent.
     *
     * @param list<TenantRouteProbe> $probes
     *
     * @return list<string>
     */
    private static function repeated(array $probes): array
    {
        $violations = [];

        foreach (\array_count_values(\array_map(self::place(...), $probes)) as $place => $times) {
            if ($times > 1) {
                $violations[] = \sprintf(
                    '%d clauses over `%s`: one clause names several resources, the first being the control.',
                    $times,
                    $place,
                );
            }
        }

        return $violations;
    }

    /**
     * Where in the request, or over what of the answer, a clause works. `fixed` and `path` fill the same place.
     */
    private static function place(TenantRouteProbe $probe): string
    {
        $kind = TenantRouteProbe::FIXED === $probe->kind ? TenantRouteProbe::PATH : $probe->kind;

        return \trim($kind . ' ' . $probe->subject);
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
        $kinds = \array_map(static fn (TenantRouteProbe $probe): string => $probe->kind, $probes);
        $listing = \implode(' ', \array_intersect($kinds, self::OF_A_LISTING));

        if (!$route->isPaginated) {
            return '' === $listing && !\in_array(TenantRouteProbe::FILTER, $kinds, true)
                ? [] : ['it answers no pages, so it has no `collection` to walk.'];
        }

        // The two are judged over the walk, so nothing may be sent between it and them.
        $follows = 1 === \preg_match('/\bcollection (?:count )?cursor\b/', \implode(' ', $kinds));

        return $follows && \in_array($listing, ['collection cursor', 'collection count cursor'], true)
            ? []
            : ['it answers pages, so it owes `collection`, `count` if it states one, and `cursor`, in that order.'];
    }

    private static function namesTheCaller(TenantRouteProbe $probe): bool
    {
        return TenantRouteProbe::PATH === $probe->kind && \in_array(TenantRouteProbe::CALLER, $probe->resources, true);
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
}
