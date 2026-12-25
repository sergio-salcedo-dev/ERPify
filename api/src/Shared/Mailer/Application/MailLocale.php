<?php

declare(strict_types=1);

namespace Erpify\Shared\Mailer\Application;

use Erpify\Shared\I18n\Application\RecipientLocale;
use Erpify\Shared\I18n\Domain\Locale;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * The language of one mail, asked for when it is sent: the one its recipient chose, else the installation's.
 *
 * It takes no request and reads no ambient locale, so a mail sent by a worker, a scheduled sweep or a command is
 * worded as the same mail sent by a request is, and the language of whoever caused the mail never reaches it.
 */
final readonly class MailLocale
{
    /**
     * @param string $installationDefault the deployment's `APP_DEFAULT_LOCALE`; anything but a language the
     *                                    application speaks is Spanish, as it is for the first page of the client
     */
    public function __construct(
        private RecipientLocale $recipientLocale,
        private LoggerInterface $logger,
        private string $installationDefault,
    ) {
    }

    /**
     * A lookup that fails costs the language and never the mail. It is reported by the failure's class alone: a
     * driver's message can quote the id it was asked about.
     */
    public function forPerson(string $userId): Locale
    {
        try {
            return $this->recipientLocale->chosenBy($userId) ?? $this->forInstallation();
        } catch (Throwable $throwable) {
            $this->warn($throwable);

            return $this->forInstallation();
        }
    }

    /** For a recipient with no account: an invitee who has not accepted yet, an operational mailbox. */
    public function forInstallation(): Locale
    {
        return Locale::tryFrom($this->installationDefault) ?? Locale::ES;
    }

    private function warn(Throwable $throwable): void
    {
        try {
            $this->logger->warning(
                "The recipient's language could not be read; the mail goes out in the installation's.",
                ['exception_class' => $throwable::class],
            );
        } catch (Throwable) {
            // The mail matters more than the line about it.
        }
    }
}
