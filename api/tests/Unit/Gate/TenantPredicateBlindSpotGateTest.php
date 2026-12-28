<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Gate;

use Erpify\Tests\Support\PlantsTenantSource;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * What a green of the predicate gate does not prove, each case a source it lets through and should not. A case that
 * starts failing is a blind spot closed: move it to the rules, and take its line out of `api/.tenant-bypass-allowlist`.
 *
 * @internal
 */
#[CoversNothing]
final class TenantPredicateBlindSpotGateTest extends TestCase
{
    use PlantsTenantSource;

    #[DataProvider('provideABlindSpotCases')]
    public function testABlindSpot(string $body): void
    {
        $this->assertSame([], $this->violationsIn($body, self::IMPORT));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideABlindSpotCases(): iterable
    {
        $scoped = "\$q = \$this->em->createQueryBuilder()->from(Bank::class, 'b')"
            . "->where('b.organizationId = :organizationId')";

        yield 'the value bound is of another organization' => [$scoped . "->setParameter('organizationId', \$other);"];
        yield 'SQL: an OR beside the predicate' => [
            self::sql('SELECT 1 FROM bank WHERE organization_id = :o OR 1 = 1'),
        ];
        yield 'SQL: a table name put together' => ["\$this->db->fetchOne(\\sprintf('SELECT 1 FROM %s', \$table));"];
        yield 'SQL: a view over the table' => [self::sql('SELECT 1 FROM bank_view')];
        yield 'a builder another method changes' => [$scoped . '; $this->widen($q);'];
        yield 'a part of the builder replaced by its name' => [$scoped . "->add('where', '1 = 1');"];
        yield 'an association followed from another entity' => [
            "\$this->em->createQueryBuilder()->from(X::class, 'x')->join('x.banks', 'b');",
        ];
        yield 'a load through a manager the source does not name' => ['$this->inherited()->find($class, $id);'];
        yield 'a row already loaded' => ['$this->em->refresh($bank); $this->em->remove($bank);'];
        yield 'a method called by a name in a variable' => ['$this->em->{$method}(Bank::class, $id);'];
    }
}
