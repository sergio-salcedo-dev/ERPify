<?php

declare(strict_types=1);

namespace Erpify\Tests\Support;

/**
 * A source written for one case of the predicate gate, read by its rules over one owned table and its entity.
 *
 * @internal test support
 */
trait PlantsTenantSource
{
    private const string ENTITY = 'Erpify\Shop\Domain\Entity\Bank';

    private const string IMPORT = 'use Erpify\Shop\Domain\Entity\Bank;';

    private static function sql(string $statement): string
    {
        return "\$this->db->fetchOne('{$statement}');";
    }

    /**
     * @return array<string, list<string>>
     */
    private function violationsIn(string $body, string $import): array
    {
        return $this->rules()->violationsIn("<?php\n{$import}\nclass R { public function load() { {$body} } }");
    }

    private function rules(): TenantPredicateRules
    {
        return new TenantPredicateRules(['bank'], [self::ENTITY => 'bank']);
    }
}
