<?php

declare(strict_types=1);

namespace Erpify\Shared\Tenancy\Infrastructure\RowSecurity;

/**
 * Judges the row-level security policies of one table as the catalog describes them.
 *
 * Permissive policies are joined with `OR`, so whatever any one of them allows is allowed and the others still read
 * as if they held. A table therefore has exactly the policy of its organization, or that one and the read arm: the
 * rows the connection has proven a key for, shown to a `SELECT` and to nothing else. Anything more, and either of
 * the two in another shape, is not a table held to an organization. A policy that refuses whoever names no
 * organization has no read arm beside it: a key is proven before the organization is known.
 *
 * A table some rows of which belong to nobody has both in a shape of their own: the first also accepts a row of nobody
 * from a connection that acts for nobody, and the second shows such a row, and never one of an organization.
 *
 * What a policy admits beside the rows of the organization is held by `NULLIF(…, false) IS NOT NULL`, which is the
 * condition itself where a policy is concerned: without it the planner divides the rows of an organization by the
 * number of organizations.
 */
final readonly class RowSecurityPolicies
{
    private const string ORGANIZATION = '(organization_id = ( SELECT current_organization() AS current_organization))';

    /** What is written may belong to nobody, and then only for a connection that acts for nobody. */
    private const string ORGANIZATION_OR_NOBODY = '(NOT (organization_id IS DISTINCT FROM ( SELECT '
        . 'current_organization() AS current_organization)))';

    /** Answers with an error, and not with nothing, to whoever names no organization. */
    private const string REFUSING = '(organization_id = ( SELECT required_organization() AS required_organization))';

    /**
     * A log some rows of which belong to nobody: such a row is written by a connection that acts for nobody, and read
     * by none. The arm after it is the one way past the organization, the rows that name a person whose identity is
     * being erased.
     */
    private const string LOG_READ = '(' . self::ORGANIZATION . ' OR (NULLIF((' . self::OF_THE_ERASED
        . '), false) IS NOT NULL))';

    private const string LOG_WRITTEN = '(' . self::ORGANIZATION_OR_NOBODY . ' OR ' . self::OF_THE_ERASED . ')';

    private const string OF_THE_ERASED = '(actor_id = ANY (( SELECT people_being_erased() AS people_being_erased)'
        . '::uuid[])) OR (resource_id = ANY (( SELECT people_being_erased() AS people_being_erased)::uuid[]))';

    /**
     * The event log, whose reach beyond the organization is another for each command, so that the one that rewrites is
     * answered by an index: what each of its three policies is for, reads and accepts.
     */
    private const array EVENT_LOG = [
        'r' => ['((tenant_id = ( SELECT current_organization() AS current_organization)) OR ((event_name)::text = ANY '
            . '(( SELECT events_being_projected() AS events_being_projected)::text[])) OR ((tenant_id IS NULL) AND '
            . '(aggregate_id = ( SELECT proven_key() AS proven_key))) OR ((( SELECT people_being_erased() AS '
            . 'people_being_erased) IS NOT NULL) AND ((aggregate_id = ANY (( SELECT people_being_erased() AS '
            . 'people_being_erased)::uuid[])) OR (event_store_uuids(payload) && ( SELECT people_being_erased() AS '
            . 'people_being_erased)) OR (event_store_uuids(metadata) && ( SELECT people_being_erased() AS '
            . 'people_being_erased)))))', null],
        'a' => [null, '((tenant_id IS NULL) OR (tenant_id = ( SELECT current_organization() AS '
            . 'current_organization)))'],
        'w' => ['((aggregate_id = ANY (( SELECT required_people_to_erase() AS required_people_to_erase)::uuid[])) OR '
            . '(event_store_uuids(payload) && ( SELECT required_people_to_erase() AS required_people_to_erase)) OR '
            . '(event_store_uuids(metadata) && ( SELECT required_people_to_erase() AS required_people_to_erase)))',
            null],
    ];

    private const string PROVEN = '\((\w+) = \( SELECT proven_key\(\) AS proven_key\)\)';

    private const string PROVEN_KEYS = '/^\(NULLIF\((?:' . self::PROVEN . '|\(' . self::PROVEN . '(?: OR '
        . self::PROVEN . ')+\)), false\) IS NOT NULL\)$/';

    private const string PROVEN_OF_NOBODY = '/^\(NULLIF\(\(\(organization_id IS NULL\) AND '
        . self::PROVEN . '\), false\) IS NOT NULL\)$/';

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

    /** Whether the policies are those of a log some rows of which belong to nobody: the audit trail's, or the event log's. */
    public function holdRowsOfALog(): bool
    {
        return $this->forced && (
            1 === \count($this->policies)
                ? self::isForEverything($this->policies[0], self::LOG_READ, self::LOG_WRITTEN)
                : $this->areOfTheEventLog()
        );
    }

    private function areOfTheEventLog(): bool
    {
        $found = [];

        foreach ($this->policies as $policy) {
            if (!$policy['permissive'] || '{0}' !== $policy['roles'] || isset($found[$policy['command']])) {
                return false;
            }

            $found[$policy['command']] = [$policy['using'], $policy['check']];
        }

        \ksort($found);
        $expected = self::EVENT_LOG;
        \ksort($expected);

        return $expected === $found;
    }

    /**
     * The column a proven key shows a row of nobody by, when the two policies are the ones of a table that has such
     * rows; null for any other table.
     */
    public function nobodysKeyColumn(): ?string
    {
        if (!$this->forced || 2 !== \count($this->policies)) {
            return null;
        }

        foreach ([$this->policies, \array_reverse($this->policies)] as [$organization, $arm]) {
            $using = (string) $arm['using'];

            if (
                self::isForEverything($organization, self::REFUSING, self::ORGANIZATION_OR_NOBODY)
                && self::isReadOnly($arm)
                && 1 === \preg_match(self::PROVEN_OF_NOBODY, $using, $match)
            ) {
                return $match[1];
            }
        }

        return null;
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
    private static function isForEverything(array $policy, ?string $using, ?string $check): bool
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
     */
    private static function isReadOnly(array $policy): bool
    {
        return [
            'permissive' => true,
            'command' => 'r',
            'roles' => '{0}',
            'using' => $policy['using'],
            'check' => null,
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

        if (
            !self::isReadOnly($policy)
            || 1 !== \preg_match(self::PROVEN_KEYS, $using)
        ) {
            return [];
        }

        \preg_match_all('/' . self::PROVEN . '/', $using, $columns);

        return $columns[1];
    }
}
