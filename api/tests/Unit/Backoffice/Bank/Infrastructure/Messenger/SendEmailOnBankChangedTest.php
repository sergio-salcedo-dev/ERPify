<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Backoffice\Bank\Infrastructure\Messenger;

use DateTimeImmutable;
use Erpify\Backoffice\Bank\Domain\Event\BankUpdatedDomainEvent;
use Erpify\Backoffice\Bank\Infrastructure\Messenger\SendEmailOnBankChanged;
use Erpify\Shared\Mailer\Application\AdministratorNotice;
use Erpify\Shared\Mailer\Application\NotificationField;
use Erpify\Shared\Mailer\Application\SendAdministratorNotice;
use Erpify\Tests\Unit\Backoffice\Bank\Domain\Event\Mother\BankCreatedDomainEventMother;
use Erpify\Tests\Unit\Backoffice\Bank\Domain\Event\Mother\BankUpdatedDomainEventMother;
use Erpify\Tests\Unit\Shared\Event\Application\RecordingDomainEventHandlerDeduplicator;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use RuntimeException;

/**
 * @internal
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects") the handler with the sender it hands its notice to
 */
#[CoversClass(SendEmailOnBankChanged::class)]
#[CoversClass(SendAdministratorNotice::class)]
#[CoversClass(AdministratorNotice::class)]
final class SendEmailOnBankChangedTest extends TestCase
{
    public function testSendsNotificationWhenClaimSucceeds(): void
    {
        $mailer = new RecordingNotificationMailer();
        $handler = $this->makeHandler(RecordingDomainEventHandlerDeduplicator::granting(), $mailer);

        $handler->onBankCreated(BankCreatedDomainEventMother::create());

        $this->assertSame(1, $mailer->sendCalls);
        $this->assertSame('bank.created.subject', $mailer->lastSubject?->key);
        $this->assertSame(
            ['bank.field.name', 'bank.field.code', 'bank.field.created_at', 'bank.field.updated_at'],
            \array_map(static fn (NotificationField $field): string => $field->label->key, $mailer->lastFields),
        );
        $this->assertInstanceOf(DateTimeImmutable::class, ($mailer->lastFields[2] ?? null)?->value);
    }

    /** An event stored with a date nobody can read still produces its mail. */
    public function testADateThatIsNotOneIsShownAsItCame(): void
    {
        $mailer = new RecordingNotificationMailer();
        $handler = $this->makeHandler(RecordingDomainEventHandlerDeduplicator::granting(), $mailer);

        $handler->onBankUpdated(BankUpdatedDomainEvent::fromPrimitives(
            '0190b0d2-7a51-7a30-9d1c-0f4f5a6b7c8d',
            ['name' => 'Acme', 'shortName' => 'ACM', 'createdAt' => 'yesterday'],
            '0190b0d2-7a51-7a30-9d1c-0f4f5a6b7c8e',
            '2017-03-08T14:22:37+00:00',
        )->ofOrganization(InMemoryAdministratorMailboxes::ORGANIZATION_ID));

        $this->assertSame('bank.updated.subject', $mailer->lastSubject?->key);
        $this->assertSame(
            ['Acme', 'ACM', 'yesterday', ''],
            \array_map(static fn (NotificationField $field): mixed => $field->value, $mailer->lastFields),
        );
    }

    public function testDoesNotSendWhenClaimIsAlreadyHeld(): void
    {
        $mailer = new RecordingNotificationMailer();
        $handler = $this->makeHandler(RecordingDomainEventHandlerDeduplicator::rejecting(), $mailer);

        $handler->onBankUpdated(BankUpdatedDomainEventMother::create());

        $this->assertSame(0, $mailer->sendCalls);
    }

    public function testReleasesClaimAndRethrowsWhenSendFails(): void
    {
        $sendFailure = new RuntimeException('SMTP unreachable');
        $deduplicator = RecordingDomainEventHandlerDeduplicator::granting();
        $handler = $this->makeHandler($deduplicator, new RecordingNotificationMailer(sendFailure: $sendFailure));

        try {
            $handler->onBankCreated(BankCreatedDomainEventMother::create());
            $this->fail('Expected the send failure to propagate.');
        } catch (RuntimeException $runtimeException) {
            $this->assertSame($sendFailure, $runtimeException);
        }

        $this->assertSame(1, $deduplicator->releaseCalls, 'a failed send must release the claim for the retry');
    }

    public function testPreservesTheSendFailureWhenReleaseAlsoFails(): void
    {
        $sendFailure = new RuntimeException('SMTP unreachable');
        $deduplicator = RecordingDomainEventHandlerDeduplicator::failingToRelease(
            new RuntimeException('claim store unreachable'),
        );
        $handler = $this->makeHandler($deduplicator, new RecordingNotificationMailer(sendFailure: $sendFailure));

        try {
            $handler->onBankCreated(BankCreatedDomainEventMother::create());
            $this->fail('Expected the original send failure to propagate.');
        } catch (RuntimeException $runtimeException) {
            // The release failure must not mask the real cause the transport needs to record.
            $this->assertSame($sendFailure, $runtimeException);
        }
    }

    private function makeHandler(
        RecordingDomainEventHandlerDeduplicator $deduplicator,
        RecordingNotificationMailer $mailer,
    ): SendEmailOnBankChanged {
        return new SendEmailOnBankChanged(new SendAdministratorNotice(
            $deduplicator,
            $mailer,
            InMemoryAdministratorMailboxes::holding('administrator@erpify.test'),
            new NullLogger(),
        ));
    }
}
