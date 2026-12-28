<?php

declare(strict_types=1);

namespace Erpify\Shared\Mailer\Infrastructure;

use DateTimeImmutable;
use DateTimeZone;
use Erpify\Shared\I18n\Domain\Locale;
use Erpify\Shared\Mailer\Application\MailLocale;
use Erpify\Shared\Mailer\Application\MailPhrase;
use Erpify\Shared\Mailer\Application\MailWording;
use Erpify\Shared\Mailer\Application\NotificationField;
use Erpify\Shared\Mailer\Application\NotificationMailer;
use Erpify\Shared\Mailer\Application\NotificationRecipient;
use IntlDateFormatter;
use Override;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Throwable;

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
        NotificationRecipient $recipient,
        MailPhrase $subject,
        array $fields,
        ?string $correlationLabel = null,
    ): void {
        $phrases = ['subject' => $subject, 'event' => new MailPhrase('notification.event')];

        foreach ($fields as $position => $field) {
            $phrases['field_' . $position] = $field->label;
        }

        $mail = $this->wording->word($phrases, $this->locale->forPerson($recipient->userId));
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

        try {
            $this->mailer->send(
                from: $this->mailFrom,
                recipientEmail: $recipient->email,
                subject: $mail->text('subject'),
                text: $body,
                html: $this->chrome->render('<pre>' . $this->chrome->escape($body) . '</pre>', $mail->locale),
            );
        } catch (MailDeliveryFailed $mailDeliveryFailed) {
            throw $mailDeliveryFailed->asSeenByTheSender();
        }
    }

    /**
     * A date keeps the offset it was handed over with, and names it. It is passed as an offset, never by the name it
     * came under: ICU does not know `Z` or `CEST`. A date it still refuses is printed as ISO 8601, because a line
     * nobody can word is no reason to lose the mail.
     */
    private function renderValue(DateTimeImmutable|string $value, Locale $locale): string
    {
        if (\is_string($value)) {
            return $value;
        }

        try {
            $formatter = new IntlDateFormatter(
                $locale->region(),
                IntlDateFormatter::LONG,
                IntlDateFormatter::LONG,
                new DateTimeZone($value->format('P')),
            );
            $written = $formatter->format($value);
        } catch (Throwable) {
            $written = false;
        }

        return \is_string($written) ? $written : $value->format(DateTimeImmutable::ATOM);
    }
}
