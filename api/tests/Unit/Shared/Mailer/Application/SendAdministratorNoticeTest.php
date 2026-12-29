<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Shared\Mailer\Application;

use Erpify\Shared\Mailer\Application\AdministratorNotice;
use Erpify\Shared\Mailer\Application\MailboxRefused;
use Erpify\Shared\Mailer\Application\MailPhrase;
use Erpify\Shared\Mailer\Application\SendAdministratorNotice;
use Erpify\Tests\Double\Mailer\InMemoryAdministratorMailboxes;
use Erpify\Tests\Double\Mailer\RecordingNotificationMailer;
use Erpify\Tests\Unit\Shared\Audit\Infrastructure\Double\RecordingLogger;
use Erpify\Tests\Unit\Shared\Event\Application\RecordingDomainEventHandlerDeduplicator;
use Override;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Throwable;

/**
 * Who of an organization hears a notice, once, and what is said of whoever does not.
 *
 * @internal
 */
#[CoversClass(SendAdministratorNotice::class)]
#[CoversClass(AdministratorNotice::class)]
final class SendAdministratorNoticeTest extends TestCase
{
    private const string ID = '0190e9c2-7b5a-7d40-9c8f-aabbccddeeff';

    private const string HANDLER = 'the handler';

    private const string EVENT = 'erpify.something.happened';

    private const string FIRST = 'first@erpify.test';

    private const string SECOND = 'second@erpify.test';

    private const string THIRD = 'third@erpify.test';

    private RecordingLogger $logger;

    private RecordingDomainEventHandlerDeduplicator $deduplicator;

    #[Override]
    protected function setUp(): void
    {
        $this->logger = new RecordingLogger();
        $this->deduplicator = RecordingDomainEventHandlerDeduplicator::granting();
    }

    public function testEveryAdministratorOfTheOrganizationOfTheNoticeIsToldAndNobodyElse(): void
    {
        $mailer = new RecordingNotificationMailer();

        $this->notify($mailer, self::FIRST, self::SECOND);

        $this->assertSame([self::FIRST, self::SECOND], $mailer->mailboxes);
        $this->assertSame([], $this->logger->records);
    }

    public function testANoticeIsClaimedByItsIdAndItsHandler(): void
    {
        $this->notify(new RecordingNotificationMailer(), self::FIRST);

        $this->assertSame([[self::ID, self::HANDLER]], $this->deduplicator->claims);
        $this->assertSame(0, $this->deduplicator->releaseCalls);
    }

    public function testANoticeAlreadyClaimedIsSentToNobody(): void
    {
        $this->deduplicator = RecordingDomainEventHandlerDeduplicator::rejecting();
        $mailer = new RecordingNotificationMailer();

        $this->notify($mailer, self::FIRST);

        $this->assertSame([], $mailer->mailboxes);
        $this->assertSame([], $this->logger->records);
    }

    public function testAClaimThatCannotBeReleasedDoesNotHideWhyTheSendFailed(): void
    {
        $this->deduplicator = RecordingDomainEventHandlerDeduplicator::failingToRelease(
            new RuntimeException('claim store unreachable'),
        );
        $failure = new RuntimeException('no answer');

        $this->assertSame(
            $failure,
            $this->failureOfNotifying(new RecordingNotificationMailer($failure), self::FIRST),
        );
        $this->assertCount(1, $this->logger->records);
        $this->assertSame(self::HANDLER, $this->logger->records[0]['context']['handler'] ?? null);
    }

    public function testARefusedMailboxNeitherSilencesTheOthersNorHasThemMailedAgain(): void
    {
        $mailer = new RecordingNotificationMailer(self::refusal(), self::FIRST);

        $this->notify($mailer, self::FIRST, self::SECOND, self::THIRD);

        $this->assertSame([self::FIRST, self::SECOND, self::THIRD], $mailer->mailboxes);
        $this->assertSame(0, $this->deduplicator->releaseCalls, 'somebody was told, so a retry would only repeat it');
        $this->assertWarned(reached: 2, missed: 1, because: MailboxRefused::class);
    }

    public function testAServerThatDoesNotAnswerIsNotAskedAgain(): void
    {
        $mailer = new RecordingNotificationMailer(new RuntimeException('no answer'), self::SECOND);

        $this->notify($mailer, self::FIRST, self::SECOND, self::THIRD);

        $this->assertSame([self::FIRST, self::SECOND], $mailer->mailboxes);
        $this->assertWarned(reached: 1, missed: 2, because: RuntimeException::class);
    }

    public function testAServerThatAnswersNobodyIsLeftToTheRetryAfterOneAttempt(): void
    {
        $failure = new RuntimeException('no answer');
        $mailer = new RecordingNotificationMailer($failure);

        $this->assertSame($failure, $this->failureOfNotifying($mailer, self::FIRST, self::SECOND));
        $this->assertSame([self::FIRST], $mailer->mailboxes);
        $this->assertSame(1, $this->deduplicator->releaseCalls);
    }

    public function testMailboxesRefusedOneByOneAreLeftToTheRetry(): void
    {
        $refusal = self::refusal();
        $mailer = new RecordingNotificationMailer($refusal);

        $this->assertSame($refusal, $this->failureOfNotifying($mailer, self::FIRST, self::SECOND));
        $this->assertSame([self::FIRST, self::SECOND], $mailer->mailboxes);
        $this->assertSame(1, $this->deduplicator->releaseCalls);
    }

    public function testAnOrganizationWithNoActiveAdministratorIsToldNothingAndThatIsLogged(): void
    {
        $mailer = new RecordingNotificationMailer();

        $this->notify($mailer);

        $this->assertSame([], $mailer->mailboxes);
        $this->assertSame(0, $this->deduplicator->releaseCalls, 'a retry would find nobody either');
        $this->assertWarned(reached: 0, missed: 0, because: null);
    }

    private function notify(RecordingNotificationMailer $mailer, string ...$administrators): void
    {
        (new SendAdministratorNotice(
            $this->deduplicator,
            $mailer,
            InMemoryAdministratorMailboxes::holding(...$administrators),
            $this->logger,
        ))->send(new AdministratorNotice(
            self::ID,
            self::HANDLER,
            InMemoryAdministratorMailboxes::ORGANIZATION_ID,
            self::EVENT,
            new MailPhrase('bank.created.subject'),
            [],
        ));
    }

    private function failureOfNotifying(RecordingNotificationMailer $mailer, string ...$administrators): Throwable
    {
        try {
            $this->notify($mailer, ...$administrators);
        } catch (Throwable $throwable) {
            return $throwable;
        }

        $this->fail('Nobody was reached and nothing was thrown, so no retry would follow.');
    }

    private function assertWarned(int $reached, int $missed, ?string $because): void
    {
        $this->assertCount(1, $this->logger->records);
        $record = $this->logger->records[0];
        $this->assertSame('warning', $record['level']);

        $this->assertSame([
            'event' => self::EVENT,
            'eventId' => self::ID,
            'organizationId' => InMemoryAdministratorMailboxes::ORGANIZATION_ID,
            'reached' => $reached,
            'missed' => $missed,
            'exception_class' => $because,
        ], $record['context']);
        $this->assertStringNotContainsString('@', (string) \json_encode($record), 'the log names nobody');
    }

    private static function refusal(): MailboxRefused
    {
        return MailboxRefused::because(new RuntimeException('refused'));
    }
}
