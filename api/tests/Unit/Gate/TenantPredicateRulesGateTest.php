<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Gate;

use Erpify\Tests\Support\PlantsTenantSource;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Each rule of the predicate gate over a source planted to break it, beside the shape it must leave alone.
 *
 * @internal
 */
#[CoversNothing]
final class TenantPredicateRulesGateTest extends TestCase
{
    use PlantsTenantSource;

    private const string SCOPED = "\$this->em->createQueryBuilder()->from(Bank::class, 'b')"
        . "->where('b.organizationId = :organizationId')->setParameter('organizationId', \$id);";

    #[DataProvider('provideASourceThatReachesEveryOrganizationIsRefusedCases')]
    public function testASourceThatReachesEveryOrganizationIsRefused(string $body, string $import = self::IMPORT): void
    {
        $this->assertSame(['load'], \array_keys($this->violationsIn($body, $import)));
    }

    /**
     * @return iterable<string, list<string>>
     */
    public static function provideASourceThatReachesEveryOrganizationIsRefusedCases(): iterable
    {
        $open = "\$this->em->createQueryBuilder()->from(%s::class, 'b')->where('b.id = :id');";

        yield 'a query with no predicate' => [\sprintf($open, 'Bank')];
        yield 'a predicate in a comment' => [
            "/* b.organizationId = :organizationId */\n// 'b.organizationId = :organizationId'\n" . \sprintf(
                $open,
                'Bank',
            ),
        ];
        yield 'a column selected and never compared' => [
            "\$this->em->createQueryBuilder()->select('b.organizationId')->from(Bank::class, 'b');",
        ];
        yield 'a second query beside a scoped one' => [self::SCOPED . \sprintf($open, 'Bank')];
        yield 'an alias in a grouped import' => [
            \sprintf($open, 'Row'),
            'use Erpify\Shop\Domain\{Port, Entity\Bank as Row};',
        ];
        yield 'the name written in full' => [\sprintf($open, '\\' . self::ENTITY), ''];
        yield 'a namespace imported half way' => [\sprintf($open, 'Entity\Bank'), 'use Erpify\Shop\Domain\Entity;'];
        yield 'a DQL string' => ["\$this->em->createQuery('SELECT b FROM " . self::ENTITY . " b');", ''];
        yield 'a join from another entity' => [
            "\$this->em->createQueryBuilder()->from(Account::class, 'a')->join(Bank::class, 'b');",
        ];
        yield 'a load by id' => ['$this->em->find(Bank::class, $id);'];
        yield 'a reference by id' => ['$this->em->getReference(Bank::class, $id);'];
        yield 'the generic repository' => ["\$this->em->getRepository(Bank::class)->findOneBy(['id' => \$id]);"];
        yield 'raw SQL' => ["\$this->db->fetchOne('SELECT total FROM bank WHERE id = :id');"];
        yield 'raw SQL split over literals' => ["\$this->db->fetchOne('SELECT total FROM ' . 'bank');"];
        yield 'raw SQL that reads the column only' => ["\$this->db->fetchOne('SELECT organization_id FROM \"bank\"');"];
        yield 'raw SQL beside a scoped statement' => [
            "\$a = 'DELETE FROM bank WHERE organization_id = :o'; \$b = 'TRUNCATE TABLE bank';",
        ];
        yield 'an insert that names no owner' => ["\$this->db->executeStatement('INSERT INTO bank (id) VALUES (1)');"];
        yield 'a table named to the connection' => ["\$this->db->delete('bank', ['id' => \$id]);"];
    }

    #[DataProvider('provideASourceThatNamesTheOrganizationIsLeftAloneCases')]
    public function testASourceThatNamesTheOrganizationIsLeftAlone(string $body, string $import = self::IMPORT): void
    {
        $this->assertSame([], $this->violationsIn($body, $import));
    }

    /**
     * @return iterable<string, list<string>>
     */
    public static function provideASourceThatNamesTheOrganizationIsLeftAloneCases(): iterable
    {
        yield 'a scoped query' => [self::SCOPED];
        yield 'a scoped query of DBAL, by the name of the column' => [
            "\$this->db->createQueryBuilder()->select('b.id')->from('bank', 'b')"
            . "->where('b.organization_id = :organizationId');",
        ];
        yield 'a scoped join of DBAL' => [
            "\$this->db->createQueryBuilder()->select('b.id')->from('bank', 'b')"
            . "->innerJoin('b', 'bank', 'c', 'c.organization_id = :organizationId')"
            . "->where('b.organization_id = :organizationId');",
        ];
        yield 'scoped SQL' => ["\$this->db->fetchOne('SELECT total FROM bank WHERE organization_id = :o');"];
        yield 'an insert that names its owner' => ["'INSERT INTO bank (id, organization_id) VALUES (1, 2)';"];
        yield 'SQL that scopes each table it joins' => [self::sql(
            'SELECT 1 FROM bank b JOIN bank c ON c.id = b.id AND c.organization_id = :o WHERE b.organization_id = :o',
        )];
        yield 'an upsert keyed by the owner' => [self::sql(
            'INSERT INTO bank (organization_id, total) VALUES (:o, 1) '
            . 'ON CONFLICT (organization_id) DO UPDATE SET total = 2',
        )];
        yield 'DQL that scopes its class' => [
            "\$this->em->createQuery('SELECT b FROM ' . Bank::class . ' b WHERE b.organizationId = :organizationId');",
        ];
        yield 'a scoped join' => [
            "\$q->from(X::class, 'x')->join(Bank::class, 'b', 'WITH', "
            . "'b.id = x.bankId AND b.organizationId = :organizationId');",
        ];
        yield 'a load of an entity nobody owns' => ['EntityManager::class; $em->find(X::class, $id);'];
        yield 'another table whose name begins alike' => ["'SELECT 1 FROM bank_account';"];
        yield 'another class of the same short name' => [
            "\$this->em->createQueryBuilder()->from(Bank::class, 'b');",
            'use Erpify\Other\Bank;',
        ];
        yield 'the entity named outside any query' => ['return Bank::class;'];
    }

    public function testARepositoryInheritingTheGenericLookupsIsRefused(): void
    {
        $source = "<?php\n" . self::IMPORT . "\nclass R extends ServiceEntityRepository {"
            . ' public function __construct($r) { parent::__construct($r, Bank::class); }'
            . " public function open() { return \$this->createQueryBuilder('b'); } }";

        $this->assertSame(['__construct', 'open'], \array_keys($this->rules()->violationsIn($source)));
    }

    public function testAConditionHeldInAPrivateConstantOfTheClassIsRead(): void
    {
        $constant = "private const string OWN = 'b.organizationId = :organizationId';";

        $this->assertSame([], $this->rules()->violationsIn($this->byConstant($constant)));
        $this->assertSame([], $this->rules()->violationsIn($this->byConstant(\str_replace(' string', '', $constant))));
        $this->assertSame([], $this->rules()->violationsIn(
            $this->byConstant($constant, "'b.id = :id')->andWhere(self::OWN"),
        ));
    }

    #[DataProvider('provideAConditionHeldAnywhereElseIsRefusedCases')]
    public function testAConditionHeldAnywhereElseIsRefused(string $constants, string $condition = 'self::OWN'): void
    {
        $this->assertSame(
            ['load'],
            \array_keys($this->rules()->violationsIn($this->byConstant($constants, $condition))),
        );
    }

    /**
     * @return iterable<string, list<string>>
     */
    public static function provideAConditionHeldAnywhereElseIsRefusedCases(): iterable
    {
        $text = "'b.organizationId = :organizationId'";
        $own = "private const string OWN = {$text};";

        yield 'a text that names no organization' => ["private const string OWN = 'b.id = :id';"];
        yield 'a text that names it for another alias' => [
            "private const string OWN = 'c.organizationId = :organizationId';",
        ];
        yield 'a text that weakens it' => [
            "private const string OWN = 'b.organizationId = :organizationId OR 1 = 1';",
        ];
        yield "another class's constant" => [$own, 'Other::OWN'];
        yield 'static::' => [$own, 'static::OWN'];
        yield 'parent::' => [$own, 'parent::OWN'];
        yield 'a constant the class does not declare' => [''];
        yield 'another constant of the class' => [$own . " private const string ELSE = 'b.id = :id';", 'self::ELSE'];
        yield 'a public constant' => ["public const string OWN = {$text};"];
        yield 'a protected constant' => ["protected const string OWN = {$text};"];
        yield 'a constant of no stated visibility' => ["const string OWN = {$text};"];
        yield 'a constant put together' => ["private const string OWN = 'b.organizationId' . ' = :organizationId';"];
        yield 'a constant that is another one' => [$own . ' private const string TWICE = self::OWN;', 'self::TWICE'];
        yield 'a constant with something after it' => [$own, "self::OWN . ' OR 1 = 1'"];
        yield 'a constant with something before it' => [$own, "'1 = 1 OR ' . self::OWN"];
        yield 'a constant chosen by a condition' => [$own, "\$all ? '1 = 1' : self::OWN"];
        yield 'a constant beside another condition' => [$own, "self::OWN, '1 = 1'"];
        yield 'a second class, which self could mean' => [$own . ' function other() { return new class { }; }'];
    }

    /** The repository of one class whose query is held to the organization by `$condition` alone. */
    private function byConstant(string $constants, string $condition = 'self::OWN'): string
    {
        return "<?php\n" . self::IMPORT . "\nclass R { {$constants} function load() { return "
            . "\$this->em->createQueryBuilder()->from(Bank::class, 'b')->where({$condition}); } }";
    }

    public function testAStatementHeldInAConstantIsRefused(): void
    {
        $source = "<?php class R { const SQL = 'DELETE FROM bank'; }";

        $this->assertSame(['class body'], \array_keys($this->rules()->violationsIn($source)));
    }
}
