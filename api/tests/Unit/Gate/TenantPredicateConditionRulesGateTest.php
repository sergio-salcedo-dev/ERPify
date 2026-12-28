<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Gate;

use Erpify\Tests\Support\PlantsTenantSource;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A source that spells the predicate and is refused all the same, because it filters nothing or filters another source,
 * and where one method's exemption ends.
 *
 * @internal
 */
#[CoversNothing]
final class TenantPredicateConditionRulesGateTest extends TestCase
{
    use PlantsTenantSource;

    #[DataProvider('provideAPredicateThatFiltersNothingOrFiltersSomethingElseIsRefusedCases')]
    public function testAPredicateThatFiltersNothingOrFiltersSomethingElseIsRefused(string $body): void
    {
        $this->assertSame(['load'], \array_keys($this->violationsIn($body, self::IMPORT)));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideAPredicateThatFiltersNothingOrFiltersSomethingElseIsRefusedCases(): iterable
    {
        $select = 'SELECT b.id FROM bank b ';

        yield 'SQL: the column compared with itself' => [
            self::sql($select . 'WHERE b.organization_id = b.organization_id'),
        ];
        yield 'SQL: compared with another column' => [
            self::sql('SELECT 1 FROM bank b JOIN x ON b.organization_id = x.organization_id'),
        ];
        yield 'SQL: negated' => [self::sql($select . 'WHERE NOT b.organization_id = :o')];
        yield 'SQL: negated in parentheses' => [self::sql($select . 'WHERE NOT (b.organization_id = :o)')];
        yield 'SQL: assigned and not compared' => [self::sql('UPDATE bank SET organization_id = :o WHERE id = :id')];
        yield 'SQL: in a comment of its own' => [self::sql($select . '/* b.organization_id = :o */')];
        yield 'SQL: the insert of what another organization has' => [
            self::sql('INSERT INTO bank (id, organization_id) SELECT id, :o FROM bank WHERE id = :id'),
        ];
        yield 'SQL: a copy into a table nobody owns' => [self::sql('INSERT INTO copy (id) SELECT id FROM bank')];
        yield 'SQL: an upsert that may meet the row of another' => [
            self::sql('INSERT INTO bank (id, organization_id) VALUES (1, 2) ON CONFLICT (id) DO UPDATE SET total = 1'),
        ];
        yield 'SQL: a table after a comma' => [self::sql('SELECT 1 FROM x, bank b WHERE x.organization_id = :o')];
        yield 'SQL: a quoted schema' => [self::sql('SELECT 1 FROM "public"."bank"')];
        yield 'SQL: a joined table whose neighbour is scoped' => [
            self::sql('SELECT 1 FROM x JOIN bank b ON b.id = x.id WHERE x.organization_id = :o'),
        ];
        yield 'SQL: twice the table and once the predicate' => [
            self::sql('SELECT 1 FROM bank b JOIN bank c ON c.id = b.id WHERE b.organization_id = :o'),
        ];
        yield 'SQL: the predicate in the ON of another join' => [
            self::sql($select . 'LEFT JOIN x ON b.organization_id = :o'),
        ];
        yield 'SQL: an unqualified predicate that may be of the subquery' => [
            self::sql('DELETE FROM bank WHERE id IN (SELECT id FROM x WHERE organization_id = :o)'),
        ];
        yield 'SQL: a line break written as one' => ['$this->db->fetchOne("SELECT 1 FROM\nbank");'];
        yield 'SQL: two literals of one PHP statement' => [
            "\$this->db->run('SELECT 1 FROM bank WHERE organization_id = :o', 'DELETE FROM bank');",
        ];
        yield 'SQL: the predicate of one branch' => [
            "\$s = \$x ? 'SELECT 1 FROM bank' : 'SELECT 1 FROM bank WHERE organization_id = :o';",
        ];
        yield 'DQL: joined to its class, negated' => [
            "\$this->em->createQuery('SELECT b FROM ' . Bank::class . ' b WHERE NOT b.organizationId = :o');",
        ];
    }

    #[DataProvider('provideAQueryWhoseOwnSourceIsNotScopedIsRefusedCases')]
    public function testAQueryWhoseOwnSourceIsNotScopedIsRefused(string $body): void
    {
        $this->assertSame(['load'], \array_keys($this->violationsIn($body, self::IMPORT)));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideAQueryWhoseOwnSourceIsNotScopedIsRefusedCases(): iterable
    {
        $where = "->where('b.organizationId = :organizationId')";
        $query = '$this->em->createQueryBuilder()';

        yield 'compared with a column' => [
            $query . "->from(Bank::class, 'b')->where('b.organizationId = b.organizationId');",
        ];
        yield 'negated' => [$query . "->from(Bank::class, 'b')->where('NOT b.organizationId = :organizationId');"];
        yield 'negated by the expression builder' => [
            $query . "->from(Bank::class, 'b')->where(\$e->not('b.organizationId = :organizationId'));",
        ];
        yield 'widened in its own string' => [
            $query . "->from(Bank::class, 'b')->where('b.organizationId = :organizationId OR 1 = 1');",
        ];
        yield 'widened by a string added to it' => [
            $query . "->from(Bank::class, 'b')->where('b.organizationId = :organizationId' . \$more);",
        ];
        yield 'widened by what is interpolated into it' => [
            $query . '->from(Bank::class, "b")->where("b.organizationId = :organizationId $more");',
        ];
        yield 'widened by a later call' => [$query . "->from(Bank::class, 'b'){$where}->orWhere('1 = 1');"];
        yield 'replaced by a later call' => [$query . "->from(Bank::class, 'b'){$where}->where('b.id = :id');"];
        yield 'a join whose neighbour is scoped' => [
            $query . "->from(Bank::class, 'b')->join(Bank::class, 'c'){$where};",
        ];
        yield 'the predicate in the condition of another join' => [
            $query . "->from(Bank::class, 'b')->leftJoin(X::class, 'x', 'WITH', 'b.organizationId = :organizationId');",
        ];
        yield 'two queries and both predicates in one' => [
            $query . "->from(Bank::class, 'b'){$where}->andWhere('b.id = :id'); "
            . $query . "->from(Bank::class, 'c')->andWhere('b.organizationId = :organizationId');",
        ];
        yield 'a builder it was given' => ["\$builder->from(Bank::class, 'b');"];
        yield 'a builder it makes' => ["(new QueryBuilder(\$this->em))->from(Bank::class, 'b');"];
        yield 'a class in a constant, beside another' => [\sprintf("%s->from(self::ENTITY, 'b'); X::class;", $query)];
        yield 'a class in a variable' => [$query . "->from(\$class, 'b');"];
        yield 'an alias in a variable' => [$query . "->from(Bank::class, \$alias){$where};"];
        yield 'a table given to the builder of the connection' => [
            "\$this->db->createQueryBuilder()->from('bank', 'b');",
        ];
        yield 'a table joined by it' => ["\$this->db->createQueryBuilder()->from('x', 'x')->join('x', 'bank', 'b');"];
        yield 'a load through a constant' => ['EntityManager::class; $em->find(self::ENTITY, $id);'];
        yield 'a load through a variable' => ['EntityManager::class; $em->find($class, $id);'];
        yield 'a reference through the class of an object' => ['$em->getReference($bank::class, $id);'];
        yield 'a repository through a variable' => ['$em->getRepository($class);'];
        yield 'a load by the full name' => ["\$em->find('" . self::ENTITY . "', \$id);"];
    }

    #[DataProvider('provideAnExemptionEndsWithItsMethodCases')]
    public function testAnExemptionEndsWithItsMethod(string $after, string $name): void
    {
        $source = "<?php class R { public function exempt() { \$a = \"{\$b}\"; 'DELETE FROM bank'; } {$after} }";

        $this->assertEqualsCanonicalizing(['exempt', $name], \array_keys($this->rules()->violationsIn($source)));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function provideAnExemptionEndsWithItsMethodCases(): iterable
    {
        yield 'a method named with a reserved word' => ["function list() { 'DELETE FROM bank'; }", 'list'];
        yield 'one returning by reference' => ["function &all() { 'DELETE FROM bank'; }", 'all'];
        yield 'a constant after it' => ["const SQL = 'DELETE FROM bank';", 'class body'];
        yield 'one after an abstract one' => [
            "abstract function none(); function list() { 'DELETE FROM bank'; }", 'list',
        ];
    }
}
