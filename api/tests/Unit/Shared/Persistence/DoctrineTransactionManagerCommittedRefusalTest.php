<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Shared\Persistence;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use Erpify\Shared\Persistence\Infrastructure\DoctrineTransactionManager;
use Erpify\Tests\Unit\Shared\Persistence\Double\CountedRefusal;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Throwable;

/**
 * A committed refusal leaves the unit COMMITTED and still reaches the caller, while every other throwable keeps
 * rolling the unit back. The doubled manager records which of the two `wrapInTransaction` did: it commits when the
 * callable returns and rolls back when it throws, which is the contract the adapter leans on.
 *
 * @internal
 */
#[CoversClass(DoctrineTransactionManager::class)]
final class DoctrineTransactionManagerCommittedRefusalTest extends TestCase
{
    /** @var list<string> */
    private array $outcomes = [];

    private int $result = 7;

    #[Test]
    public function aCommittedRefusalCommitsTheUnitAndIsRethrownAfterTheCommit(): void
    {
        $refusal = new CountedRefusal('the count stands');

        $this->assertSame($refusal, $this->thrownOutOf($refusal), 'the very refusal reaches the caller, unwrapped');
        $this->assertSame(['commit'], $this->outcomes);
    }

    #[Test]
    public function anyOtherThrowableStillRollsTheUnitBack(): void
    {
        $failure = new RuntimeException('an ordinary failure');

        $this->assertSame($failure, $this->thrownOutOf($failure));
        $this->assertSame(['rollback'], $this->outcomes);
    }

    #[Test]
    public function aUnitThatReturnsHandsBackItsResult(): void
    {
        $this->assertSame(7, $this->transactionManager()->transactional(fn (): int => $this->result));
        $this->assertSame(['commit'], $this->outcomes);
    }

    /**
     * Runs a unit that throws `$throwable` and answers what reached the caller, or null when nothing did.
     */
    private function thrownOutOf(Throwable $throwable): ?Throwable
    {
        try {
            $this->transactionManager()->transactional(static function () use ($throwable): int {
                throw $throwable;
            });
        } catch (Throwable $caught) {
            return $caught;
        }

        return null;
    }

    private function transactionManager(): DoctrineTransactionManager
    {
        $entityManager = $this->createStub(EntityManagerInterface::class);
        $entityManager->method('isOpen')->willReturn(true);
        $entityManager->method('wrapInTransaction')->willReturnCallback(
            function (callable $operation): mixed {
                try {
                    $result = $operation();
                } catch (Throwable $throwable) {
                    $this->outcomes[] = 'rollback';

                    throw $throwable;
                }

                $this->outcomes[] = 'commit';

                return $result;
            },
        );

        return new DoctrineTransactionManager($entityManager, $this->createStub(ManagerRegistry::class));
    }
}
