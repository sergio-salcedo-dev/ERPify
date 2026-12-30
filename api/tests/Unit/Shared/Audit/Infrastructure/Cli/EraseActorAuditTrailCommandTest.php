<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Shared\Audit\Infrastructure\Cli;

use Erpify\Shared\Audit\Application\AuditActorAnonymiser;
use Erpify\Shared\Audit\Application\AuditLogger;
use Erpify\Shared\Audit\Application\EraseActorAuditTrail;
use Erpify\Shared\Audit\Domain\AuditLevel;
use Erpify\Shared\Audit\Infrastructure\Cli\EraseActorAuditTrailCommand;
use Erpify\Tests\Unit\Iam\Identity\Application\InlineTransactionManager;
use Erpify\Tests\Unit\Shared\Audit\Infrastructure\Double\FailingAuditLogger;
use Erpify\Tests\Unit\Shared\Audit\Infrastructure\Double\RecordingAuditActorAnonymiser;
use Erpify\Tests\Unit\Shared\Audit\Infrastructure\Double\RecordingAuditLogger;
use Erpify\Tests\Unit\Shared\Audit\Infrastructure\Double\ThrowingAuditActorAnonymiser;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * @internal
 *
 * @SuppressWarnings("PHPMD.TooManyPublicMethods") one case per outcome of the command's exit-code contract
 */
#[CoversClass(EraseActorAuditTrailCommand::class)]
final class EraseActorAuditTrailCommandTest extends TestCase
{
    private const string ACTOR_ID = '550e8400-e29b-41d4-a716-446655440000';

    public function testItRejectsAMalformedActorIdBeforeTouchingTheDatabase(): void
    {
        $anonymiser = new RecordingAuditActorAnonymiser(0);
        $logger = new RecordingAuditLogger();
        $tester = $this->testerFor($anonymiser, $logger);

        $exitCode = $tester->execute(['actor-id' => 'not-a-uuid']);

        $this->assertSame(Command::INVALID, $exitCode);
        $this->assertSame(0, $anonymiser->previews, 'a malformed id never reaches the database');
        $this->assertCount(0, $anonymiser->anonymisedActorIds);
        $this->assertCount(0, $logger->records);
    }

    /**
     * Both readings of the preview, because the empty trail takes a branch of its own and says something
     * different: an operator told "no rows were changed" over a trail that never had any learns nothing
     * about whether the id was the one they meant. Asserting each verdict AND the absence of the other is
     * what makes deleting that branch red — with the non-empty row alone the suite stays green.
     */
    #[DataProvider('provideDryRunReportsTheCountWithoutMutatingOrAuditingCases')]
    public function testDryRunReportsTheCountWithoutMutatingOrAuditing(
        int $matchCount,
        string $verdict,
        string $refuted,
    ): void {
        $anonymiser = new RecordingAuditActorAnonymiser($matchCount);
        $logger = new RecordingAuditLogger();
        $tester = $this->testerFor($anonymiser, $logger);

        $exitCode = $tester->execute(['actor-id' => self::ACTOR_ID, '--dry-run' => true]);

        $this->assertSame(Command::SUCCESS, $exitCode);
        $this->assertStringContainsString(\sprintf('Rows matched: %d', $matchCount), $tester->getDisplay());
        $this->assertStringContainsString($verdict, $tester->getDisplay());
        $this->assertStringNotContainsString($refuted, $tester->getDisplay());
        $this->assertCount(0, $anonymiser->anonymisedActorIds, 'dry run never mutates');
        $this->assertCount(0, $logger->records, 'dry run never audits');
    }

    /**
     * @return iterable<string, array{int, string, string}>
     */
    public static function provideDryRunReportsTheCountWithoutMutatingOrAuditingCases(): iterable
    {
        yield 'a trail with rows' => [3, 'Dry run', 'nothing to erase'];
        yield 'a trail with none' => [0, 'nothing to erase', 'Dry run'];
    }

    /** A request made to one company is another act, so the operator reads how far this one goes before it goes. */
    public function testItAsksAboutEveryOrganizationTheRowsAreOf(): void
    {
        $tester = $this->testerFor(new RecordingAuditActorAnonymiser(5, holders: 3), new RecordingAuditLogger());
        $tester->setInputs(['no']);

        $tester->execute(['actor-id' => self::ACTOR_ID]);

        $said = (string) \preg_replace('/\s+/', ' ', $tester->getDisplay());
        $this->assertStringContainsString('Rows matched: 5, of 3 organization(s)', $said);
        $this->assertStringContainsString('in every organization, 3 of them', $said);
        $this->assertStringContainsString('identity:membership:remove', $said);
    }

    /**
     * The operator is asked even when the trail holds nothing, because a question conditional on the subject
     * hands a run that cannot answer it an exit code describing that subject. An affirmative answer then
     * authorises the statement rather than a verdict taken from the preview: the count was read before the
     * operator answered, so rows can arrive while they think, and what settles "there was nothing to erase"
     * is `affectedRows` — beside the write, where both sibling erasures also decide it.
     */
    public function testItDoesNothingWhenNoRowsMatch(): void
    {
        $anonymiser = new RecordingAuditActorAnonymiser(0);
        $logger = new RecordingAuditLogger();
        $tester = $this->testerFor($anonymiser, $logger);
        $tester->setInputs(['yes']);

        $exitCode = $tester->execute(['actor-id' => self::ACTOR_ID]);

        $this->assertSame(Command::SUCCESS, $exitCode);
        $this->assertStringContainsString('Irreversibly anonymise 0 row(s)', $tester->getDisplay());
        $this->assertStringContainsString('nothing to erase', $tester->getDisplay());
        $this->assertSame(
            [self::ACTOR_ID],
            $anonymiser->anonymisedActorIds,
            'the answer authorises the statement; its own result, not the preview, decides the outcome',
        );
        $this->assertCount(0, $logger->records, 'an UPDATE that matched nothing is not evidence of an erasure');
    }

    public function testItErasesAndAuditsTheErasureWithThePseudonymNeverTheOriginalId(): void
    {
        $anonymiser = new RecordingAuditActorAnonymiser(2);
        $logger = new RecordingAuditLogger();
        $tester = $this->testerFor($anonymiser, $logger);

        $exitCode = $tester->execute(['actor-id' => self::ACTOR_ID, '--force' => true]);

        $this->assertSame(Command::SUCCESS, $exitCode);
        $this->assertSame([self::ACTOR_ID], $anonymiser->anonymisedActorIds);
        $this->assertCount(1, $logger->records, 'a real erasure self-audits exactly once');

        $record = $logger->records[0];
        $this->assertSame('GDPR_ERASURE_EXECUTED', $record['action']);
        $this->assertSame(AuditLevel::SECURITY, $record['level']);

        $metadata = $record['metadata'];
        $this->assertArrayHasKey('anonymized_actor_id', $metadata);
        $this->assertArrayHasKey('affected_rows', $metadata);
        $this->assertSame($anonymiser->pseudonym, $metadata['anonymized_actor_id']);
        $this->assertSame(2, $metadata['affected_rows']);
        $this->assertNotSame(self::ACTOR_ID, $metadata['anonymized_actor_id'], 'the original id is never logged');
        $this->assertSame(0, $anonymiser->previews, '--force needs no preview; affectedRows is authoritative');
    }

    /**
     * The self-audit failing means the transaction rolled back, so the erasure did not happen: an ordinary
     * `FAILURE` that is safe to repeat, and there is no "erased but unrecorded" outcome to give a code of its own.
     * The rollback itself is the use case's, proved against a real database by the functional test.
     */
    public function testItReportsAnOrdinaryFailureWhenTheSelfAuditFails(): void
    {
        $tester = $this->testerFor(new RecordingAuditActorAnonymiser(2), new FailingAuditLogger());

        $exitCode = $tester->execute(['actor-id' => self::ACTOR_ID, '--force' => true]);

        $this->assertSame(Command::FAILURE, $exitCode);

        $display = $tester->getDisplay();
        $this->assertStringContainsString('Erasure failed', $display);
        $this->assertStringContainsString('safe to repeat', $display);
        $this->assertStringContainsString('--dry-run', $display, 'the operator is told how to settle a lost commit');
        $this->assertStringNotContainsString('do not re-run', $display, 'nothing was erased, so a re-run is allowed');
    }

    /**
     * A driver can quote the very id the run was asked to erase. The command echoes the id its operator typed, so what
     * must not appear is the driver's own quotation of it inside the failure report.
     */
    public function testAFailureDoesNotRepeatTheValueTheDriverQuoted(): void
    {
        $tester = $this->testerFor(
            ThrowingAuditActorAnonymiser::onAnonymiseWithMessage('DETAIL: Key (actor_id)=(' . self::ACTOR_ID . ')'),
            new RecordingAuditLogger(),
        );

        $tester->execute(['actor-id' => self::ACTOR_ID, '--force' => true]);

        $this->assertStringNotContainsString('actor_id)=(' . self::ACTOR_ID, $tester->getDisplay());
        $this->assertStringContainsString('actor_id)=(<id>)', $tester->getDisplay());
    }

    /**
     * `--force` takes no preview, so this is the one path that can reach the `UPDATE` for an actor whose rows
     * are already gone. The self-audit must not fire: `AuditErasureEvidence` exempts this action from the
     * retention prune for ever, so a row written here is an immortal claim that an erasure happened when the
     * statement matched nothing.
     */
    public function testAForcedRunOverAnAlreadyErasedActorAuditsNothing(): void
    {
        $anonymiser = new RecordingAuditActorAnonymiser(5, affectedRows: 0);
        $logger = new RecordingAuditLogger();
        $tester = $this->testerFor($anonymiser, $logger);

        $exitCode = $tester->execute(['actor-id' => self::ACTOR_ID, '--force' => true]);

        $this->assertSame(Command::SUCCESS, $exitCode);
        $this->assertSame([self::ACTOR_ID], $anonymiser->anonymisedActorIds, 'the statement did run');
        $this->assertCount(0, $logger->records, 'an UPDATE that matched nothing is not evidence of an erasure');
    }

    /**
     * A trail that cannot be counted is `FAILURE` and not `INVALID`: a database that cannot answer is exactly
     * what a caller should retry, and `INVALID` is the code this command's contract tells it never to retry
     * on. Both reading paths are covered, because they call the count from different branches.
     */
    #[DataProvider('provideAFailedRowCountIsReportedAsAFailureCases')]
    public function testAFailedRowCountIsReportedAsAFailure(bool $dryRun): void
    {
        $logger = new RecordingAuditLogger();
        $tester = $this->testerFor(ThrowingAuditActorAnonymiser::onCount(), $logger);

        $arguments = ['actor-id' => self::ACTOR_ID];

        if ($dryRun) {
            $arguments['--dry-run'] = true;
        }

        $exitCode = $tester->execute($arguments);

        $this->assertSame(Command::FAILURE, $exitCode);
        $this->assertStringContainsString('Could not read', $tester->getDisplay());
        $this->assertCount(0, $logger->records);
    }

    /**
     * @return iterable<string, array{bool}>
     */
    public static function provideAFailedRowCountIsReportedAsAFailureCases(): iterable
    {
        yield 'the confirmation preview' => [false];
        yield 'the dry run' => [true];
    }

    /**
     * The `UPDATE` failing is the one outcome the exit code cannot describe on its own: a connection lost
     * at the commit can commit without acknowledging, so the message must say how to settle it.
     */
    public function testAFailedAnonymisationIsReportedAsAFailure(): void
    {
        $logger = new RecordingAuditLogger();
        $tester = $this->testerFor(ThrowingAuditActorAnonymiser::onAnonymise(), $logger);

        $exitCode = $tester->execute(['actor-id' => self::ACTOR_ID, '--force' => true]);

        $this->assertSame(Command::FAILURE, $exitCode);
        $this->assertStringContainsString('Erasure failed', $tester->getDisplay());
        $this->assertStringContainsString('--dry-run', $tester->getDisplay(), 'the operator is told how to verify');
        $this->assertCount(0, $logger->records, 'an erasure that did not complete is not self-audited');
    }

    private function testerFor(AuditActorAnonymiser $anonymiser, AuditLogger $logger): CommandTester
    {
        return new CommandTester(new EraseActorAuditTrailCommand(
            $anonymiser,
            new EraseActorAuditTrail($anonymiser, $logger, new InlineTransactionManager()),
        ));
    }
}
