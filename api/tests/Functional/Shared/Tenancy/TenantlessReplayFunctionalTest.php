<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Shared\Tenancy;

use Closure;
use DateTimeImmutable;
use Erpify\Shared\Tenancy\Infrastructure\Messenger\RefuseTenantlessDeliveryMiddleware;
use Erpify\Shared\Tenancy\Infrastructure\Messenger\TenantlessRefusal;
use Erpify\Shared\Tenancy\Infrastructure\ScopedTenantContext;
use Erpify\Tests\Functional\Shared\Correlation\Fixtures\CorrelationProbeMessage;
use Erpify\Tests\Functional\Shared\Correlation\Fixtures\CorrelationProbeRig;
use Erpify\Tests\Functional\Shared\Correlation\Fixtures\DrivesCorrelationProbes;
use Erpify\Tests\Functional\Shared\Tenancy\Fixtures\TenantBoundProbeHandler;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\Handler\HandlersLocator;

/**
 * A refused message survives every way of replaying it. Messenger deletes a message that fails for good while
 * it is being replayed, so a refusal that said "for good" there would destroy the only copy.
 *
 * Driven through Messenger's own command and worker over a Doctrine failure queue, because what is claimed is
 * that the row is still there and that neither of them meets it again before it ends.
 *
 * @internal
 */
#[CoversClass(RefuseTenantlessDeliveryMiddleware::class)]
#[CoversClass(TenantlessRefusal::class)]
final class TenantlessReplayFunctionalTest extends KernelTestCase
{
    use DrivesCorrelationProbes;

    /**
     * @param Closure(CorrelationProbeRig, string): void $replay
     */
    #[Test]
    #[DataProvider('provideAReplayThatIsRefusedLeavesTheMessageInTheFailureQueueCases')]
    public function aReplayThatIsRefusedLeavesTheMessageInTheFailureQueue(Closure $replay): void
    {
        $rig = $this->rigWhoseHandlerIsTenantBound();
        $rig->bus()->dispatch(new CorrelationProbeMessage('of-none'));
        $rig->consume(1);

        foreach (['first', 'second', 'third'] as $attempt) {
            $before = $this->theOnlyDeadLetter();
            $this->assertCount(1, $rig->deadLetters()->entries(), $attempt . ' replay: nothing to replay');

            $replay($rig, $before);

            $after = $this->theOnlyDeadLetter();
            $this->assertNotSame($before, $after, $attempt . ' replay: the message was never attempted');
            $this->assertGreaterThanOrEqual(
                TenantlessRefusal::REPLAY_DELAY_MS / 1000,
                $this->hiddenFor($after),
                'a command emptying the queue meets the message again',
            );
            $this->letTheDelayPass($after);
        }

        $entry = $rig->deadLetters()->entries()[0] ?? null;
        $this->assertInstanceOf(DateTimeImmutable::class, $entry?->failedAt, 'the backlog alarm cannot age it');
        $this->assertSame([], $rig->handled());
    }

    /**
     * @return iterable<string, array{Closure(CorrelationProbeRig, string): void}>
     */
    public static function provideAReplayThatIsRefusedLeavesTheMessageInTheFailureQueueCases(): iterable
    {
        yield 'by id' => [static function (CorrelationProbeRig $rig, string $id): void {
            $rig->retryCommand()->execute(['id' => [$id], '--force' => true], ['interactive' => false]);
        }];
        yield 'all of them, forced' => [static function (CorrelationProbeRig $rig): void {
            $rig->retryCommand()->execute(['--force' => true]);
        }];
        yield 'all of them, answering retry' => [static function (CorrelationProbeRig $rig): void {
            $rig->retryCommand()->setInputs(['retry'])->execute([]);
        }];
        yield 'a worker on the failure queue' => [static function (CorrelationProbeRig $rig): void {
            $rig->consumeDeadLetters();
        }];
    }

    private function rigWhoseHandlerIsTenantBound(): CorrelationProbeRig
    {
        $declared = new HandlersLocator([CorrelationProbeMessage::class => [new TenantBoundProbeHandler()]]);

        return $this->rig('doctrine', null, [
            new RefuseTenantlessDeliveryMiddleware($this->service(ScopedTenantContext::class), $declared),
        ]);
    }

    private function theOnlyDeadLetter(): string
    {
        $ids = $this->connection->fetchFirstColumn(
            'SELECT id FROM messenger_messages WHERE queue_name = ?',
            [CorrelationProbeRig::FAILED_QUEUE],
        );
        $this->assertCount(1, $ids, 'the refusal lost the message or copied it');
        $this->assertIsNumeric($ids[0]);

        return (string) $ids[0];
    }

    private function hiddenFor(string $id): int
    {
        $seconds = $this->connection->fetchOne(
            'SELECT EXTRACT(EPOCH FROM available_at - created_at)::int FROM messenger_messages WHERE id = ?',
            [$id],
        );
        $this->assertIsInt($seconds);

        return $seconds;
    }

    private function letTheDelayPass(string $id): void
    {
        $this->connection->executeStatement(
            "UPDATE messenger_messages SET available_at = created_at - INTERVAL '1 minute' WHERE id = ?",
            [$id],
        );
    }
}
