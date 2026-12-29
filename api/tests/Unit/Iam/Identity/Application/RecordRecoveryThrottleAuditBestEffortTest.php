<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Iam\Identity\Application;

use Erpify\Iam\Identity\Application\FulfilIdentityErasure;
use Erpify\Iam\Identity\Application\RecordRecoveryThrottleAuditBestEffort;
use Erpify\Iam\Identity\Application\ReportsAuditFailureSafely;
use Erpify\Shared\Audit\Domain\AuditLevel;
use Erpify\Shared\Audit\Domain\AuditResource;
use Erpify\Tests\Unit\Iam\Identity\Domain\Entity\Mother\UserMother;
use Erpify\Tests\Unit\Shared\Audit\Infrastructure\Double\FailingAuditLogger;
use Erpify\Tests\Unit\Shared\Audit\Infrastructure\Double\RecordingAuditLogger;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\CoversTrait;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Psr\Log\LogLevel;
use RuntimeException;

/**
 * The swallow-and-log contract of the recovery-throttle projection, and the two things about the row that
 * carry a privacy consequence: what it names, and what it must never carry.
 *
 * Two budget doubles rather than one — granted, refused and throwing are three distinct contracts here, and
 * the third is what a misconfigured limit does in production — which is what puts the collaborator count over
 * the threshold.
 *
 * @internal
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 */
#[CoversClass(RecordRecoveryThrottleAuditBestEffort::class)]
#[CoversTrait(ReportsAuditFailureSafely::class)]
final class RecordRecoveryThrottleAuditBestEffortTest extends TestCase
{
    public function testAResolvableAddressIsRecordedAgainstItsSubject(): void
    {
        $auditLogger = new RecordingAuditLogger();

        $this->recorder($auditLogger)->record(UserMother::DEFAULT_EMAIL);

        $this->assertCount(1, $auditLogger->records);
        $record = $auditLogger->records[0];
        $this->assertSame('PASSWORD_RECOVERY_THROTTLED', $record['action']);
        $this->assertSame(AuditLevel::SECURITY, $record['level']);

        $resource = $record['resource'];
        $this->assertInstanceOf(AuditResource::class, $resource);
        // Reached through the erasure owner's constant, never a second 'User' literal: the type denotes a
        // natural person, so the file spelling it is the one the registry names as obliged to erase it.
        $this->assertSame(FulfilIdentityErasure::SUBJECT_RESOURCE_TYPE, $resource->type);
        $this->assertSame(UserMother::DEFAULT_ID, $resource->id);
    }

    public function testAnAddressThatNamesNobodyIsStillRecorded(): void
    {
        // Withholding the row would carry the same existence bit in its absence while losing the signal of a
        // sweep against addresses that match no identity.
        $auditLogger = new RecordingAuditLogger();

        $this->recorder($auditLogger)->record('nobody@erpify.test');

        $this->assertCount(1, $auditLogger->records);
        $this->assertNotInstanceOf(AuditResource::class, $auditLogger->records[0]['resource']);
    }

    public function testAMalformedAddressIsRecordedWithoutAResource(): void
    {
        $auditLogger = new RecordingAuditLogger();

        $this->recorder($auditLogger)->record('not-an-address');

        $this->assertCount(1, $auditLogger->records);
        $this->assertNotInstanceOf(AuditResource::class, $auditLogger->records[0]['resource']);
    }

    public function testTheRowCarriesNoTraceOfTheRequestedAddress(): void
    {
        // The address is a person datum whose erasure nothing owns: the anonymisers rewrite actor_id and
        // resource_id and never touch metadata, and every control keeping person ids out of metadata matches
        // by id against identity_user, so an address there would be invisible to all of them.
        $auditLogger = new RecordingAuditLogger();

        $this->recorder($auditLogger)->record(UserMother::DEFAULT_EMAIL);

        $this->assertCount(1, $auditLogger->records);
        $metadata = $auditLogger->records[0]['metadata'];
        // The case-insensitive sweep runs over the WHOLE sealed row, not over `metadata` alone: asserting
        // emptiness first would make it dead code, which is what it was.
        $this->assertStringNotContainsStringIgnoringCase(
            UserMother::DEFAULT_EMAIL,
            \json_encode($auditLogger->records[0], JSON_THROW_ON_ERROR),
        );
        $this->assertSame([], $metadata);
    }

    public function testASpentBudgetSuppressesTheWriteEntirely(): void
    {
        $auditLogger = new RecordingAuditLogger();

        $this->recorder($auditLogger, new FixedRecoveryThrottleAuditBudget(granted: false))
            ->record(UserMother::DEFAULT_EMAIL)
        ;

        $this->assertSame([], $auditLogger->records);
    }

    public function testAClaimThatFailsIsSwallowedAndLoggedRatherThanEscaping(): void
    {
        // The claim is not the write, and it can fail on its own account: `RATE_LIMIT_..._LIMIT=0` makes the
        // limiter reject every reservation with an InvalidArgumentException. Outside the swallow that surfaced
        // on exactly the refused requests and nowhere else.
        $logger = new RecordingLogger();
        $auditLogger = new RecordingAuditLogger();

        (new RecordRecoveryThrottleAuditBestEffort(
            new ThrowingRecoveryThrottleAuditBudget(),
            new InMemoryIdentityRowLock(new InMemoryUserRepository(UserMother::create())),
            IdentityAudits::to($auditLogger),
            $logger,
        ))->record(UserMother::DEFAULT_EMAIL);

        $this->assertSame([], $auditLogger->records);
        $this->assertCount(1, $logger->records);
        $this->assertSame(LogLevel::ERROR, $logger->records[0]['level']);
        $this->assertSame('budget', $logger->records[0]['context']['phase'] ?? null);
    }

    public function testAFailedWriteIsSwallowedAndLoggedAtError(): void
    {
        $failure = new RuntimeException('audit_log is unavailable');
        $logger = new RecordingLogger();

        (new RecordRecoveryThrottleAuditBestEffort(
            new FixedRecoveryThrottleAuditBudget(granted: true),
            new InMemoryIdentityRowLock(new InMemoryUserRepository(UserMother::create())),
            IdentityAudits::to(new FailingAuditLogger($failure)),
            $logger,
        ))->record(UserMother::DEFAULT_EMAIL);

        $this->assertCount(
            1,
            $logger->records,
            'A swallowed projection failure that logs nothing is an observation that silently did not happen.',
        );
        $this->assertSame(LogLevel::ERROR, $logger->records[0]['level']);
        $this->assertSame('write', $logger->records[0]['context']['phase'] ?? null);
        $this->assertSame($failure, $logger->records[0]['context']['exception'] ?? null);
    }

    public function testACommitThatFailsIsSwallowedAndReportedAsTheCommitPhase(): void
    {
        // The row is written and only the COMMIT fails — a serialization failure, a lost connection — so the
        // report has to say the write got that far rather than blaming the INSERT.
        $failure = new RuntimeException('could not serialize access');
        $identityRows = new InMemoryIdentityRowLock(new InMemoryUserRepository(UserMother::create()));
        $identityRows->onRelease = static fn (): never => throw $failure;

        $logger = new RecordingLogger();

        (new RecordRecoveryThrottleAuditBestEffort(
            new FixedRecoveryThrottleAuditBudget(granted: true),
            $identityRows,
            IdentityAudits::to(new RecordingAuditLogger()),
            $logger,
        ))->record(UserMother::DEFAULT_EMAIL);

        $this->assertCount(1, $logger->records);
        $this->assertSame(LogLevel::ERROR, $logger->records[0]['level']);
        $this->assertSame('commit', $logger->records[0]['context']['phase'] ?? null);
        $this->assertSame($failure, $logger->records[0]['context']['exception'] ?? null);
    }

    public function testTheLogLineNamesNeitherTheAddressNorTheSubject(): void
    {
        $logger = new RecordingLogger();

        (new RecordRecoveryThrottleAuditBestEffort(
            new FixedRecoveryThrottleAuditBudget(granted: true),
            new InMemoryIdentityRowLock(new InMemoryUserRepository(UserMother::create())),
            IdentityAudits::to(new FailingAuditLogger()),
            $logger,
        ))->record(UserMother::DEFAULT_EMAIL);

        $this->assertCount(1, $logger->records);
        $record = $logger->records[0];
        $this->assertStringNotContainsStringIgnoringCase(UserMother::DEFAULT_EMAIL, $record['message']);
        $this->assertStringNotContainsString(UserMother::DEFAULT_ID, $record['message']);
        $this->assertSame(['phase', 'exception'], \array_keys($record['context']));
    }

    public function testALoggerFailureWhileReportingDoesNotEscape(): void
    {
        // The outer catch protects the write and the budget claim; nothing protected the report of a
        // failure. A failing sink used to escape from INSIDE the catch and abort
        // ProblemDetailsAuthenticationFailureHandler's neutral response, which catches only DbalException.
        $this->expectNotToPerformAssertions();

        $logger = $this->createStub(LoggerInterface::class);
        $logger->method('error')->willThrowException(new RuntimeException('stderr pipe closed'));

        (new RecordRecoveryThrottleAuditBestEffort(
            new FixedRecoveryThrottleAuditBudget(granted: true),
            new InMemoryIdentityRowLock(new InMemoryUserRepository(UserMother::create())),
            IdentityAudits::to(new FailingAuditLogger()),
            $logger,
        ))->record(UserMother::DEFAULT_EMAIL);
    }

    private function recorder(
        RecordingAuditLogger $auditLogger,
        ?FixedRecoveryThrottleAuditBudget $budget = null,
    ): RecordRecoveryThrottleAuditBestEffort {
        return new RecordRecoveryThrottleAuditBestEffort(
            $budget ?? new FixedRecoveryThrottleAuditBudget(granted: true),
            new InMemoryIdentityRowLock(new InMemoryUserRepository(UserMother::create())),
            IdentityAudits::to($auditLogger),
            new RecordingLogger(),
        );
    }
}
