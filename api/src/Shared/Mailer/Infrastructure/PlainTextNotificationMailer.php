<?php

declare(strict_types=1);

namespace Erpify\Shared\Mailer\Infrastructure;

use DateTimeImmutable;
use Erpify\Shared\I18n\Domain\Locale;
use Erpify\Shared\Mailer\Application\MailLocale;
use Erpify\Shared\Mailer\Application\MailPhrase;
use Erpify\Shared\Mailer\Application\MailWording;
use Erpify\Shared\Mailer\Application\NotificationField;
use Erpify\Shared\Mailer\Application\NotificationMailer;
use IntlDateFormatter;
use Override;
use SensitiveParameter;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * {@link NotificationMailer} using plain text plus an HTML body wrapped in a `pre` element (Symfony Mailer).
 */
#[AsAlias(NotificationMailer::class)]
final readonly class PlainTextNotificationMailer implements NotificationMailer
{
    public function __construct(
        private RedactingMailer $mailer,
        #[Autowire(env: 'MAILER_FROM')]
        private string $mailFrom,
        private BulletproofEmailChrome $chrome,
        private MailWording $wording,
        private MailLocale $locale,
    ) {
    }

    /**
     * @param list<NotificationField> $fields
     */
    #[Override]
    public function send(
        #[SensitiveParameter]
        string $to,
        MailPhrase $subject,
        array $fields,
        ?string $correlationLabel = null,
    ): void {
        $phrases = ['subject' => $subject, 'event' => new MailPhrase('notification.event')];

        foreach ($fields as $position => $field) {
            $phrases['field_' . $position] = $field->label;
        }

        $mail = $this->wording->word($phrases, $this->locale->forInstallation());
        $lines = null === $correlationLabel || '' === $correlationLabel
            ? []
            : [\sprintf('%s: %s', $mail->text('event'), $correlationLabel), ''];

        foreach ($fields as $position => $field) {
            $lines[] = \sprintf(
                '%s: %s',
                $mail->text('field_' . $position),
                $this->renderValue($field->value, $mail->locale),
            );
        }

        $body = \implode("\n", $lines);

        $this->mailer->send(
            from: $this->mailFrom,
            recipientEmail: $to,
            subject: $mail->text('subject'),
            text: $body,
            html: $this->chrome->render('<pre>' . $this->chrome->escape($body) . '</pre>', $mail->locale),
        );
    }

    /** A date keeps the offset it was handed over with, and names it. */
    private function renderValue(DateTimeImmutable|string $value, Locale $locale): string
    {
        if (\is_string($value)) {
            return $value;
        }

        $formatter = new IntlDateFormatter(
            $locale->value,
            IntlDateFormatter::LONG,
            IntlDateFormatter::LONG,
            $value->getTimezone(),
        );
        $written = $formatter->format($value);

        return \is_string($written) ? $written : $value->format(DateTimeImmutable::ATOM);
    }
}
