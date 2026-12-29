<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Shared\Mailer\Infrastructure;

use Erpify\Shared\I18n\Domain\Locale;
use Erpify\Shared\Mailer\Application\MailPhrase;
use Erpify\Shared\Mailer\Infrastructure\AppBaseUrl;
use Erpify\Shared\Mailer\Infrastructure\BulletproofEmailChrome;
use Erpify\Shared\Mailer\Infrastructure\DeliverableSecurityTransport;
use Erpify\Shared\Mailer\Infrastructure\RedactingMailer;
use Erpify\Shared\Mailer\Infrastructure\SecurityLinkEmailContent;
use Erpify\Shared\Mailer\Infrastructure\SecurityLinkMailer;
use Erpify\Shared\Mailer\Infrastructure\SecurityMailerMisconfigured;
use Erpify\Shared\Mailer\Infrastructure\SecuritySenderAddress;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;

/**
 * @internal
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects") the mailer and the parts it is built from
 */
#[CoversClass(SecurityLinkMailer::class)]
#[CoversClass(SecurityLinkEmailContent::class)]
#[CoversClass(SecurityMailerMisconfigured::class)]
final class SecurityLinkMailerTest extends TestCase
{
    private const string FROM = 'noreply@erpify.local';

    private const string BASE_URL = 'https://app.erpify.test/';

    private const string RECIPIENT = 'user@erpify.test';

    private const string TOKEN = 'tokenid.secret';

    private const string EXPECTED_LINK = 'https://app.erpify.test/reset-password?token=tokenid.secret';

    public function testSetsTheEnvelopeFromContent(): void
    {
        $email = $this->send();

        $this->assertSame('Reset your ERPify password', $email->getSubject());
        $this->assertSame([self::FROM], $this->addresses($email->getFrom()));
        $this->assertSame([self::RECIPIENT], $this->addresses($email->getTo()));
    }

    public function testBuildsTheTextBodyWithTheLinkBetweenLeadAndTrailer(): void
    {
        $expected = \implode("\n", [
            'You requested to reset your ERPify password.',
            '',
            'Open this link to set a new password (it expires in one hour):',
            self::EXPECTED_LINK,
            '',
            'When you reset it, we will sign out all your open sessions for security.',
            'If you did not request this change, you can ignore this message: your password will not change.',
        ]);

        $this->assertSame($expected, $this->send()->getTextBody());
    }

    public function testHtmlBodyPutsTheSameLinkInTheButtonAndInTheClear(): void
    {
        $html = $this->send()->getHtmlBody();

        $this->assertIsString($html);
        $this->assertStringContainsString('<!doctype html>', $html);
        $this->assertStringContainsString('Reset password', $html);
        $this->assertStringContainsString('>' . self::EXPECTED_LINK . '</p>', $html);
        $this->assertStringContainsString('class="erpify-btn" href="' . self::EXPECTED_LINK . '"', $html);
    }

    public function testANonHttpsBaseUrlFailsLoudlyOutsideLocalEnvironments(): void
    {
        // Defence in depth: a misconfigured production base URL must never emit a credential-bearing link
        // over plaintext http — the send aborts before any mail is built.
        $mailer = new CapturingMailer();
        $sut = $this->mailer(
            $mailer,
            from: 'seguridad@erpify.com',
            baseUrl: 'http://app.erpify.example',
            environment: 'prod',
        );

        $this->expectException(SecurityMailerMisconfigured::class);

        try {
            $sut->send($this->content(), self::RECIPIENT, self::TOKEN, Locale::EN);
        } finally {
            $this->assertNotInstanceOf(Email::class, $mailer->lastEmail);
        }
    }

    public function testAnHttpsBaseUrlSendsOutsideLocalEnvironments(): void
    {
        $mailer = new CapturingMailer();
        $this->mailer($mailer, from: 'seguridad@erpify.com', environment: 'prod')
            ->send($this->content(), self::RECIPIENT, self::TOKEN, Locale::EN)
        ;

        $this->assertInstanceOf(Email::class, $mailer->lastEmail);
    }

    public function testTheLocalHttpBaseUrlStillSendsInDev(): void
    {
        $mailer = new CapturingMailer();
        $this->mailer($mailer, baseUrl: 'http://localhost')
            ->send($this->content(), self::RECIPIENT, self::TOKEN, Locale::EN)
        ;

        $this->assertInstanceOf(Email::class, $mailer->lastEmail);
    }

    private function send(): Email
    {
        $mailer = new CapturingMailer();
        $this->mailer($mailer)->send($this->content(), self::RECIPIENT, self::TOKEN, Locale::EN);

        $email = $mailer->lastEmail;
        $this->assertInstanceOf(Email::class, $email);

        return $email;
    }

    private function mailer(
        CapturingMailer $mailer,
        string $from = self::FROM,
        string $baseUrl = self::BASE_URL,
        string $environment = 'dev',
    ): SecurityLinkMailer {
        return new SecurityLinkMailer(
            new RedactingMailer($mailer),
            new SecuritySenderAddress($from, $environment),
            new AppBaseUrl($baseUrl, $environment),
            new BulletproofEmailChrome(),
            new DeliverableSecurityTransport('smtp://localhost', $environment),
            MailBench::wording(),
        );
    }

    /**
     * @param array<Address> $addresses
     *
     * @return list<string>
     */
    private function addresses(array $addresses): array
    {
        return \array_values(
            \array_map(static fn (Address $address): string => $address->getAddress(), $addresses),
        );
    }

    private function content(): SecurityLinkEmailContent
    {
        return new SecurityLinkEmailContent(
            path: '/reset-password',
            subject: new MailPhrase('password_reset.subject'),
            lead: new MailPhrase('password_reset.lead'),
            instruction: new MailPhrase('password_reset.instruction'),
            detail: new MailPhrase('password_reset.detail'),
            action: new MailPhrase('password_reset.action'),
            ignore: new MailPhrase('password_reset.ignore'),
            consequence: new MailPhrase('password_reset.consequence'),
        );
    }
}
