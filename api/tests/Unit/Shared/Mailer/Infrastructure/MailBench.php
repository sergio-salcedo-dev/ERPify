<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Shared\Mailer\Infrastructure;

use Erpify\Shared\I18n\Application\MessageCatalogue;
use Erpify\Shared\I18n\Domain\Locale;
use Erpify\Shared\I18n\Infrastructure\SymfonyMessageCatalogue;
use Erpify\Shared\Mailer\Application\MailLocale;
use Erpify\Shared\Mailer\Application\MailWording;
use Erpify\Shared\Mailer\Infrastructure\AppBaseUrl;
use Erpify\Shared\Mailer\Infrastructure\BulletproofEmailChrome;
use Erpify\Shared\Mailer\Infrastructure\DeliverableSecurityTransport;
use Erpify\Shared\Mailer\Infrastructure\PlainTextNotificationMailer;
use Erpify\Shared\Mailer\Infrastructure\RedactingMailer;
use Erpify\Shared\Mailer\Infrastructure\SecurityLinkMailer;
use Erpify\Shared\Mailer\Infrastructure\SecurityNoticeMailer;
use Erpify\Shared\Mailer\Infrastructure\SecuritySenderAddress;
use Erpify\Tests\Double\I18n\FixedRecipientLocale;
use Psr\Log\NullLogger;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Translation\Loader\YamlFileLoader;
use Symfony\Component\Translation\Translator;

/**
 * The mail collaborators over the catalogues the application ships, so a sender's test reads the words a person does.
 *
 * @internal
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects") it builds the whole mail surface
 */
final class MailBench
{
    public const string FROM = 'seguridad@erpify.test';

    public const string APP = 'https://app.erpify.test';

    public static function catalogue(): MessageCatalogue
    {
        $translator = new Translator(Locale::source()->value);
        $translator->addLoader('yaml', new YamlFileLoader());

        foreach (Locale::cases() as $locale) {
            $translator->addResource(
                'yaml',
                \sprintf('%s/translations/mail+intl-icu.%s.yaml', \dirname(__DIR__, 5), $locale->value),
                $locale->value,
                MailWording::DOMAIN . '+intl-icu',
            );
        }

        return new SymfonyMessageCatalogue($translator);
    }

    public static function wording(): MailWording
    {
        return new MailWording(self::catalogue(), new NullLogger());
    }

    /** Every person has chosen `$chosen`, or nobody has and the installation speaks `$installation`. */
    public static function locale(?Locale $chosen = null, Locale $installation = Locale::EN): MailLocale
    {
        return new MailLocale(new FixedRecipientLocale($chosen), new NullLogger(), $installation->value);
    }

    public static function sender(): SecuritySenderAddress
    {
        return new SecuritySenderAddress(self::FROM, 'dev');
    }

    public static function notices(
        MailerInterface $mailer,
        ?DeliverableSecurityTransport $transport = null,
    ): SecurityNoticeMailer {
        return new SecurityNoticeMailer(
            new RedactingMailer($mailer),
            self::sender(),
            new BulletproofEmailChrome(),
            $transport ?? new DeliverableSecurityTransport('smtp://localhost', 'dev'),
            self::wording(),
        );
    }

    public static function notifications(MailerInterface $mailer, Locale $installation): PlainTextNotificationMailer
    {
        return new PlainTextNotificationMailer(
            new RedactingMailer($mailer),
            'noreply@erpify.test',
            new BulletproofEmailChrome(),
            self::wording(),
            self::locale(installation: $installation),
        );
    }

    public static function links(MailerInterface $mailer): SecurityLinkMailer
    {
        return new SecurityLinkMailer(
            new RedactingMailer($mailer),
            self::sender(),
            new AppBaseUrl(self::APP, 'dev'),
            new BulletproofEmailChrome(),
            new DeliverableSecurityTransport('smtp://localhost', 'dev'),
            self::wording(),
        );
    }
}
