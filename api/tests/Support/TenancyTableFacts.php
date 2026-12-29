<?php

declare(strict_types=1);

namespace Erpify\Tests\Support;

/**
 * What the migrated database, and the entity mapped to it, say about one table's tenancy.
 *
 * @internal test support
 */
final readonly class TenancyTableFacts
{
    /**
     * @param array<string, array{type: string, nullable: bool}> $columns
     * @param list<string>                                       $uniquesWithoutOrganization non-primary unique indexes
     *                                                                                       that omit the organization
     * @param bool|null                                          $entityFixesOrganization    whether the mapped entity
     *                                                                                       holds it in a readonly
     *                                                                                       property; `null` when no
     *                                                                                       entity maps the table
     * @param bool                                               $holdsRowsToOrganization    whether forced row-level
     *                                                                                       security compares each row
     *                                                                                       read and each row written
     *                                                                                       with the organization of
     *                                                                                       the connection
     * @param list<string>                                       $provenKeyColumns           those a second policy, for
     *                                                                                       reads alone, compares with
     *                                                                                       the proven key
     * @param bool                                               $holdsSharedRows            whether the policy is the
     *                                                                                       one of a log some rows of
     *                                                                                       which belong to nobody
     * @param string|null                                        $nobodysKeyColumn           the one a proven key shows
     *                                                                                       a row of nobody by, where
     *                                                                                       the policies are those of a
     *                                                                                       table that has such rows
     */
    public function __construct(
        public array $columns,
        public bool $referencesOrganization,
        public bool $hasOrganizationLedIndex,
        public array $uniquesWithoutOrganization,
        public ?bool $entityFixesOrganization,
        public bool $holdsRowsToOrganization,
        public bool $holdsSharedRows,
        public array $provenKeyColumns = [],
        public ?string $nobodysKeyColumn = null,
    ) {
    }
}
