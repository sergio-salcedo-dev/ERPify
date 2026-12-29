<?php

declare(strict_types=1);

namespace Erpify\Tests\Support;

/**
 * Judges the row-level security policies of one table as the catalog describes them.
 *
 * Permissive policies are joined with `OR`, so whatever any one of them allows is allowed and the others still read
 * as if they held. A table therefore has exactly the policy of its organization, or that one and the read arm: the
 * rows the connection has proven a key for, shown to a `SELECT` and to nothing else. Anything more, and either of
 * the two in another shape, is not a table held to an organization. A policy that refuses whoever names no
 * organization has no read arm beside it: a key is proven before the organization is known.
 *
 * @internal test support
 */
final readonly class RowSecurityPolicies
{
    private const string ORGANIZATION = '(organization_id = ( SELECT current_organization() AS current_organization))';

    /** Answers with an error, and not with nothing, to whoever names no organization. */
    private const string REFUSING = '(organization_id = ( SELECT required_organization() AS required_organization))';

    /**
     * A log some rows of which belong to nobody: such a row is written by a connection that acts for nobody, and read
     * by none. The arm after it is the one way past the organization, the rows that name a person whose identity is
     * being erased.
     */
    private const string LOG_READ = '(' . self::ORGANIZATION . self::OF_THE_ERASED . ')';

    private const string LOG_WRITTEN = '((NOT (organization_id IS DISTINCT FROM ( SELECT current_organization() '
        . 'AS current_organization)))' . self::OF_THE_ERASED . ')';

    private const string OF_THE_ERASED = ' OR (actor_id = ANY (( SELECT people_being_erased() AS people_being_erased)'
        . '::uuid[])) OR (resource_id = ANY (( SELECT people_being_erased() AS people_being_erased)::uuid[]))';

    private const string PROVEN = '\((\w+) = \( SELECT proven_key\(\) AS proven_key\)\)';

    /**
     * @param list<array{permissive: bool, command: string, roles: string, using: ?string, check: ?string}> $policies
     */
    public function __construct(private bool $forced, private array $policies)
    {
    }

    public function holdRowsToOrganization(): bool
    {
        $others = \array_filter($this->policies, static fn (array $policy): bool => !self::isOfOrganization($policy));

        return $this->forced
            && 1 === \count($this->policies) - \count($others)
            && \count($others) === ([] === $this->provenKeyColumns() ? 0 : 1)
            && ([] === $others || !\array_any($this->policies, self::refusesNobody(...)));
    }

    /** Whether the one policy is that of a log some rows of which belong to nobody. */
    public function holdRowsOfALog(): bool
    {
        return $this->forced
            && 1 === \count($this->policies)
            && self::isForEverything($this->policies[0], self::LOG_READ, self::LOG_WRITTEN);
    }

    /**
     * @return list<string> the columns the read arm compares with the proven key; none when there is no such arm
     */
    public function provenKeyColumns(): array
    {
        foreach ($this->policies as $policy) {
            $columns = self::comparedWithProvenKey($policy);

            if ([] !== $columns) {
                return $columns;
            }
        }

        return [];
    }

    /**
     * @param array{permissive: bool, command: string, roles: string, using: ?string, check: ?string} $policy
     */
    private static function isOfOrganization(array $policy): bool
    {
        return self::isForEverything($policy, self::ORGANIZATION, self::ORGANIZATION) || self::refusesNobody($policy);
    }

    /**
     * @param array{permissive: bool, command: string, roles: string, using: ?string, check: ?string} $policy
     */
    private static function refusesNobody(array $policy): bool
    {
        return self::isForEverything($policy, self::REFUSING, self::REFUSING);
    }

    /**
     * @param array{permissive: bool, command: string, roles: string, using: ?string, check: ?string} $policy
     */
    private static function isForEverything(array $policy, string $using, string $check): bool
    {
        return [
            'permissive' => true,
            'command' => '*',
            'roles' => '{0}',
            'using' => $using,
            'check' => $check,
        ] === $policy;
    }

    /**
     * @param array{permissive: bool, command: string, roles: string, using: ?string, check: ?string} $policy
     *
     * @return list<string>
     */
    private static function comparedWithProvenKey(array $policy): array
    {
        $using = (string) $policy['using'];
        $isReadOnly = ['permissive' => true, 'command' => 'r', 'roles' => '{0}', 'using' => $using, 'check' => null];

        if (
            $isReadOnly !== $policy
            || 1 !== \preg_match(\sprintf('/^(?:%1$s|\(%1$s(?: OR %1$s)+\))$/', self::PROVEN), $using)
        ) {
            return [];
        }

        \preg_match_all('/' . self::PROVEN . '/', $using, $columns);

        return $columns[1];
    }
}
