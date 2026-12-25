<?php

declare(strict_types=1);

namespace Erpify\Shared\Mailer\Infrastructure;

use Erpify\Shared\I18n\Domain\Locale;
use Erpify\Shared\Mailer\Application\MailWording;
use Erpify\Shared\Mailer\Application\WordedMail;
use SensitiveParameter;

/**
 * Renders and sends a linkless security notice: a heads-up with no link, no button and no token, which is what sets
 * it apart from {@see SecurityLinkMailer}. Each caller supplies its copy as a {@see SecurityNotice} and the language
 * of its recipient; the envelope lives in {@see BulletproofEmailChrome} and the sender policy in
 * {@see SecuritySenderAddress}.
 */
final readonly class SecurityNoticeMailer
{
    private const string PARAGRAPH = '<p style="font-size:16px;line-height:1.5;margin:0 0 16px;">%s</p>';

    private const string CONTACT = '<p style="font-size:13px;line-height:1.5;color:#6b7280;margin:0;">%s</p>';

    public function __construct(
        private RedactingMailer $mailer,
        private SecuritySenderAddress $securityFrom,
        private BulletproofEmailChrome $chrome,
        private DeliverableSecurityTransport $transport,
        private MailWording $wording,
    ) {
    }

    public function send(SecurityNotice $notice, #[SensitiveParameter] string $recipientEmail, Locale $locale): void
    {
        $this->transport->ensureDeliverable();

        $mail = $this->wording->word($this->phrasesOf($notice), $locale);
        $fact = \implode(' ', \array_map(
            static fn (int $position): string => $mail->text('fact_' . $position),
            \array_keys($notice->facts),
        ));

        $this->mailer->send(
            from: $this->securityFrom->toString(),
            recipientEmail: $recipientEmail,
            subject: $mail->text('subject'),
            text: $this->textBody($mail, $fact),
            html: $this->htmlBody($mail, $fact),
        );
    }

    /**
     * @return array<string, \Erpify\Shared\Mailer\Application\MailPhrase>
     */
    private function phrasesOf(SecurityNotice $notice): array
    {
        $phrases = ['subject' => $notice->subject, 'contact' => $notice->contact];

        foreach ($notice->facts as $position => $fact) {
            $phrases['fact_' . $position] = $fact;
        }

        return $phrases + \array_filter(['guidance' => $notice->guidance, 'emphasis' => $notice->emphasis]);
    }

    private function textBody(WordedMail $mail, string $fact): string
    {
        $paragraphs = $mail->has('guidance')
            ? [$fact, $mail->text('guidance'), $mail->text('contact')]
            : [$fact, $mail->text('contact')];

        return \implode("\n\n", $paragraphs);
    }

    private function htmlBody(WordedMail $mail, string $fact): string
    {
        $html = \sprintf(self::PARAGRAPH, $this->chrome->escape($fact));

        if ($mail->has('guidance')) {
            $html .= \sprintf(self::PARAGRAPH, $this->guidanceHtml($mail));
        }

        return $this->chrome->render(
            $html . \sprintf(self::CONTACT, $this->chrome->escape($mail->text('contact'))),
            $mail->locale,
        );
    }

    /** Both are escaped before one is looked for in the other, so the bold marks the only markup in the paragraph. */
    private function guidanceHtml(WordedMail $mail): string
    {
        $guidance = $this->chrome->escape($mail->text('guidance'));

        if (!$mail->has('emphasis')) {
            return $guidance;
        }

        $emphasis = $this->chrome->escape($mail->text('emphasis'));

        return \str_replace($emphasis, '<strong>' . $emphasis . '</strong>', $guidance);
    }
}
