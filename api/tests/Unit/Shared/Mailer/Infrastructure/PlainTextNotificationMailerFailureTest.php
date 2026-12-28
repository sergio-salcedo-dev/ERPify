<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Shared\Mailer\Infrastructure;

use Erpify\Shared\I18n\Domain\Locale;
use Erpify\Shared\Mailer\Application\MailboxRefused;
use Erpify\Shared\Mailer\Application\MailPhrase;
use Erpify\Shared\Mailer\Application\NotificationRecipient;
use Erpify\Shared\Mailer\Infrastructure\MailDeliveryFailed;
use Erpify\Shared\Mailer\Infrastructure\PlainTextNotificationMailer;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\Mailer\MailerInterface;
use Throwable;

/**
 * @internal
 */
#[CoversClass(PlainTextNotificationMailer::class)]
#[CoversClass(MailDeliveryFailed::class)]
final class PlainTextNotificationMailerFailureTest extends TestCase
{
    /**
     * @param class-string<Throwable> $raised
     */
    #[DataProvider('provideAFailureSaysWhetherTheNextMailboxIsWorthTryingCases')]
    public function testAFailureSaysWhetherTheNextMailboxIsWorthTrying(int $code, string $raised): void
    {
        $mailer = $this->createStub(MailerInterface::class);
        $mailer->method('send')->willThrowException(MailDeliveryFailed::from(new RuntimeException('', $code)));

        $this->expectException($raised);

        MailBench::notifications($mailer, Locale::EN)->send(
            new NotificationRecipient('0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4b01', 'administrator@erpify.test'),
            new MailPhrase('bank.created.subject'),
            [],
        );
    }

    /**
     * @return iterable<string, array{int, class-string<Throwable>}>
     */
    public static function provideAFailureSaysWhetherTheNextMailboxIsWorthTryingCases(): iterable
    {
        yield 'the mailbox is refused' => [550, MailboxRefused::class];
        yield 'nobody answers' => [0, MailDeliveryFailed::class];
    }
}
