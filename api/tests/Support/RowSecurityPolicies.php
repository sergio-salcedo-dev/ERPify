<?php

declare(strict_types=1);

namespace Erpify\Tests\Support;

/**
 * Judges the row-level security policies of one table as the catalog describes them.
 *
 * Permissive policies are joined with `OR`, so whatever any one of them allows is allowed and the others still read
 * as if they held. A table therefore has exactly the policy of its organization, or that one and the read arm: the
 * rows the connection has proven a key for, shown to a `SELECT` and to nothing else. Anything more, and either of
 * the two in another shape, is not a table held to an organization.
 *
 * @internal test support
 */
final readonly class RowSecurityPolicies
{
    /** The second answers with an error, not with nothing, to a connection that names no organization. */
    private const array ORGANIZATION = [
        '(organization_id = ( SELECT current_organization() AS current_organization))',
        '(organization_id = ( SELECT required_organization() AS required_organization))',
    ];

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
            && \count($others) === ([] === $this->provenKeyColumns() ? 0 : 1);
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
        return \in_array($policy['using'], self::ORGANIZATION, true) && [
            'permissive' => true,
            'command' => '*',
            'roles' => '{0}',
            'using' => $policy['using'],
            'check' => $policy['using'],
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
