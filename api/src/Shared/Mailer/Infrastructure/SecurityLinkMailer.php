<?php

declare(strict_types=1);

namespace Erpify\Shared\Mailer\Infrastructure;

use Erpify\Shared\I18n\Domain\Locale;
use Erpify\Shared\Mailer\Application\MailPhrase;
use Erpify\Shared\Mailer\Application\MailWording;
use Erpify\Shared\Mailer\Application\WordedMail;
use SensitiveParameter;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Renders and sends a "single bulletproof link" security email — a plain-text fallback plus a dark-mode-aware
 * HTML body with one CTA button and a copy-paste link fallback. Each caller (the invitation and password-reset
 * adapters) supplies its copy and route via {@see SecurityLinkEmailContent}, and the language of its recipient;
 * the shared envelope lives in {@see BulletproofEmailChrome} and the sender policy in {@see SecuritySenderAddress}.
 *
 * The link is assembled from the app base URL and the token and HTML-escaped in the body — the raw token rides
 * only in that emailed URL, never in a log or event. The send is synchronous on purpose: routing Symfony's
 * `SendEmailMessage` to a queued transport would serialise the whole Email — plaintext token included — into
 * the transport table and the `failed` queue, so a token-bearing email must never ride a transport. Callers
 * wrap the send best-effort, which is what keeps their uniform response from turning a mailer fault into a 500.
 */
final readonly class SecurityLinkMailer
{
    /**
     * @see SecuritySenderAddress::LOCAL_ENVIRONMENTS — same rationale: dev/test run on `http://localhost`
     * by design, so the HTTPS guard targets a misconfigured deploy, not the developer loop.
     */
    private const array LOCAL_ENVIRONMENTS = ['dev', 'test'];

    public function __construct(
        private RedactingMailer $mailer,
        private SecuritySenderAddress $securityFrom,
        #[Autowire(env: 'DEFAULT_URI')]
        private string $appBaseUrl,
        private BulletproofEmailChrome $chrome,
        #[Autowire(param: 'kernel.environment')]
        private string $environment,
        private DeliverableSecurityTransport $transport,
        private MailWording $wording,
    ) {
    }

    public function send(
        SecurityLinkEmailContent $content,
        #[SensitiveParameter]
        string $recipientEmail,
        #[SensitiveParameter]
        string $token,
        Locale $locale,
    ): void {
        $this->transport->ensureDeliverable();

        // Defence in depth over the single link-assembly point: a deploy whose base URL is not HTTPS must
        // fail loudly here rather than email a credential-bearing link an on-path attacker could read.
        if (
            !\in_array($this->environment, self::LOCAL_ENVIRONMENTS, true)
            && !\str_starts_with($this->appBaseUrl, 'https://')
        ) {
            throw SecurityMailerMisconfigured::nonHttpsBaseUrl();
        }

        $link = \rtrim($this->appBaseUrl, '/') . $content->path . '?token=' . \rawurlencode($token);

        $mail = $this->wording->word($this->phrasesOf($content), $locale);

        $this->mailer->send(
            from: $this->securityFrom->toString(),
            recipientEmail: $recipientEmail,
            subject: $mail->text('subject'),
            text: $this->textBody($mail, $link),
            html: $this->htmlBody($mail, $link),
        );
    }

    /**
     * @return array<string, MailPhrase>
     */
    private function phrasesOf(SecurityLinkEmailContent $content): array
    {
        return \array_filter([
            'subject' => $content->subject,
            'lead' => $content->lead,
            'instruction' => $content->instruction,
            'consequence' => $content->consequence,
            'detail' => $content->detail,
            'action' => $content->action,
            'fallback' => new MailPhrase('link.fallback'),
            'ignore' => $content->ignore,
        ]);
    }

    private function textBody(WordedMail $mail, string $link): string
    {
        $afterTheLink = $mail->has('consequence')
            ? [$mail->text('consequence'), $mail->text('ignore')]
            : [$mail->text('ignore')];

        return \implode("\n", [$mail->text('lead'), '', $mail->text('instruction'), $link, '', ...$afterTheLink]);
    }

    private function htmlBody(WordedMail $mail, string $link): string
    {
        $safeLink = $this->chrome->escape($link);

        return $this->chrome->render(<<<HTML
            <p style="font-size:16px;line-height:1.5;margin:0 0 16px;">
              {$this->html($mail, 'lead')}
            </p>
            <p style="font-size:16px;line-height:1.5;margin:0 0 24px;">
              {$this->html($mail, 'detail')}
            </p>
            <p style="margin:0 0 24px;">
              <a class="erpify-btn" href="{$safeLink}"
                 style="display:inline-block;padding:14px 28px;background:#2f5cd9;color:#ffffff;
                        text-decoration:none;border-radius:8px;font-size:16px;font-weight:bold;">
                {$this->html($mail, 'action')}
              </a>
            </p>
            <p style="font-size:13px;line-height:1.5;color:#6b7280;margin:0 0 8px;">
              {$this->html($mail, 'fallback')}
            </p>
            <p style="font-size:13px;line-height:1.5;word-break:break-all;margin:0 0 24px;">{$safeLink}</p>
            <p style="font-size:12px;line-height:1.5;color:#9ca3af;margin:0;">
              {$this->html($mail, 'ignore')}
            </p>
            HTML, $mail->locale);
    }

    private function html(WordedMail $mail, string $part): string
    {
        return $this->chrome->escape($mail->text($part));
    }
}
