<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Iam\Identity\Infrastructure\Mail;

use Closure;
use DateTimeImmutable;
use Erpify\Iam\Identity\Application\UntoldSecondStepFacts;
use Erpify\Iam\Identity\Domain\MailRecipient;
use Erpify\Iam\Identity\Infrastructure\Mail\SymfonyAccountLockedEmailSender;
use Erpify\Iam\Identity\Infrastructure\Mail\SymfonyPasswordChangedEmailSender;
use Erpify\Iam\Identity\Infrastructure\Mail\SymfonyPasswordResetEmailSender;
use Erpify\Iam\Identity\Infrastructure\Mail\SymfonySecondFactorEnabledEmailSender;
use Erpify\Iam\Identity\Infrastructure\Mail\SymfonySecondStepNoticeEmailSender;
use Erpify\Shared\I18n\Domain\Locale;
use Erpify\Shared\Mailer\Application\MailLocale;
use Erpify\Tests\Double\I18n\FixedRecipientLocale;
use Erpify\Tests\Unit\Shared\Mailer\Infrastructure\CapturingMailer;
use Erpify\Tests\Unit\Shared\Mailer\Infrastructure\MailBench;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Mime\Email;

/**
 * Every mail Identity sends, in each language: the subject and the body are the recipient's, whatever the
 * installation's language is, and nothing but the words changes between the two.
 *
 * @internal
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects") one case per mail, so every sender is here
 * @SuppressWarnings("PHPMD.ExcessiveClassLength") and so is every mail
 */
#[CoversClass(SymfonyAccountLockedEmailSender::class)]
#[CoversClass(SymfonyPasswordChangedEmailSender::class)]
#[CoversClass(SymfonyPasswordResetEmailSender::class)]
#[CoversClass(SymfonySecondFactorEnabledEmailSender::class)]
#[CoversClass(SymfonySecondStepNoticeEmailSender::class)]
final class IdentityMailsInEachLanguageTest extends TestCase
{
    private const string PERSON = '0190b0d2-7a51-7a30-9d1c-0f4f5a6b7c8d';

    private const string ENGLISH_WORDS = '/\b(?:your|password|account|contact)\b/i';

    private const string SPANISH_WORDS = '/\b(?:tu|contraseña|cuenta|contacta)\b/iu';

    private const string LINK = MailBench::APP . '/reset-password?token=id.secret%2B1';

    /**
     * @param Closure(CapturingMailer, MailLocale, MailRecipient): void $send
     */
    #[DataProvider('provideAMailIsWholeInItsRecipientsLanguageCases')]
    public function testAMailIsWholeInItsRecipientsLanguage(
        Locale $locale,
        Closure $send,
        string $subject,
        string $sentence,
    ): void {
        $other = Locale::EN === $locale ? Locale::ES : Locale::EN;
        $languages = new FixedRecipientLocale($locale);
        $mailer = new CapturingMailer();

        $send(
            $mailer,
            new MailLocale($languages, new NullLogger(), $other->value),
            new MailRecipient(self::PERSON, 'reader@erpify.test'),
        );

        $email = $mailer->lastEmail;
        $this->assertInstanceOf(Email::class, $email);
        $text = $email->getTextBody();
        $html = $email->getHtmlBody();
        $this->assertIsString($text);
        $this->assertIsString($html);

        $this->assertSame([self::PERSON], $languages->askedAbout, 'the language is that of who receives it');
        $this->assertSame($subject, $email->getSubject());
        $this->assertStringContainsString($sentence, $text);
        $this->assertStringContainsString($sentence, $html);
        $this->assertStringContainsString('<html lang="' . $locale->value . '">', $html);
        $this->assertStringNotContainsString('{contact}', $text . $html);
        // One word of the other language in either body is a mail worded in two.
        $this->assertDoesNotMatchRegularExpression(
            Locale::EN === $locale ? self::SPANISH_WORDS : self::ENGLISH_WORDS,
            (string) \preg_replace('~https?://\S+~', '', $text . \strip_tags($html)),
        );
    }

    /**
     * @return iterable<string, array{
     *     Locale,
     *     Closure(CapturingMailer, MailLocale, MailRecipient): void,
     *     string,
     *     string,
     * }>
     */
    public static function provideAMailIsWholeInItsRecipientsLanguageCases(): iterable
    {
        foreach (self::mails() as $name => [$send, $english, $spanish]) {
            yield $name . ', en' => [Locale::EN, $send, ...$english];
            yield $name . ', es' => [Locale::ES, $send, ...$spanish];
        }
    }

    #[DataProvider('provideTheResetLinkIsTheSameInBothLanguagesCases')]
    public function testTheResetLinkIsTheSameInBothLanguages(Locale $locale): void
    {
        $mailer = new CapturingMailer();
        (new SymfonyPasswordResetEmailSender(MailBench::links($mailer), MailBench::locale($locale)))
            ->send(new MailRecipient(self::PERSON, 'reader@erpify.test'), 'id.secret+1')
        ;

        $this->assertStringContainsString("\n" . self::LINK . "\n", (string) $mailer->lastEmail?->getTextBody());
        $this->assertStringContainsString('href="' . self::LINK . '"', (string) $mailer->lastEmail?->getHtmlBody());
    }

    /**
     * @return iterable<string, array{Locale}>
     */
    public static function provideTheResetLinkIsTheSameInBothLanguagesCases(): iterable
    {
        foreach (Locale::cases() as $locale) {
            yield $locale->value => [$locale];
        }
    }

    /**
     * Two readers of one worker, one after the other: the second mail keeps nothing of the first one's language.
     */
    public function testOneRecipientsLanguageDoesNotReachTheNextOnes(): void
    {
        $subjects = [];
        $mailer = new CapturingMailer();
        $notices = MailBench::notices($mailer);

        foreach ([Locale::ES, null, Locale::ES, Locale::EN] as $chosen) {
            (new SymfonyPasswordChangedEmailSender($notices, MailBench::sender(), MailBench::locale($chosen)))
                ->send(new MailRecipient(self::PERSON, 'reader@erpify.test'))
            ;
            $subjects[] = $mailer->lastEmail?->getSubject();
        }

        $this->assertSame([
            'Tu contraseña de ERPify ha cambiado',
            'Your ERPify password has changed',
            'Tu contraseña de ERPify ha cambiado',
            'Your ERPify password has changed',
        ], $subjects);
    }

    /**
     * @return iterable<string, array{
     *     Closure(CapturingMailer, MailLocale, MailRecipient): void,
     *     array{string, string},
     *     array{string, string},
     * }> the send, then the subject and one sentence of the body in English and in Spanish
     */
    private static function mails(): iterable
    {
        yield 'the password reset' => [
            static function (CapturingMailer $mailer, MailLocale $locale, MailRecipient $to): void {
                (new SymfonyPasswordResetEmailSender(MailBench::links($mailer), $locale))->send($to, 'id.secret');
            },
            ['Reset your ERPify password', 'You requested to reset your ERPify password.'],
            ['Restablece tu contraseña de ERPify', 'Has solicitado restablecer tu contraseña de ERPify.'],
        ];

        yield 'the password changed' => [
            static function (CapturingMailer $mailer, MailLocale $locale, MailRecipient $to): void {
                (new SymfonyPasswordChangedEmailSender(MailBench::notices($mailer), MailBench::sender(), $locale))
                    ->send($to)
                ;
            },
            ['Your ERPify password has changed', 'If neither works, contact ' . MailBench::FROM . ' immediately.'],
            ['Tu contraseña de ERPify ha cambiado', 'Si ninguna funciona, contacta de inmediato con '],
        ];

        yield 'the second factor enabled' => [
            static function (CapturingMailer $mailer, MailLocale $locale, MailRecipient $to): void {
                (new SymfonySecondFactorEnabledEmailSender(MailBench::notices($mailer), MailBench::sender(), $locale))
                    ->send($to)
                ;
            },
            ['Two-step verification is now on for your ERPify account', 'Contact ' . MailBench::FROM . ' immediately.'],
            [
                'La verificación en dos pasos está activada en tu cuenta de ERPify',
                'Contacta de inmediato con ' . MailBench::FROM . '.',
            ],
        ];

        yield from self::noticesOfTheLockout();
        yield from self::alertsOfTheLockout();

        yield from self::noticesOfTheSecondStep();

        yield from self::noticesOfTheRecoveryCodes();

        yield from self::noticesOfTheSecondFactor();
    }

    /**
     * @return iterable<string, array{
     *     Closure(CapturingMailer, MailLocale, MailRecipient): void,
     *     array{string, string},
     *     array{string, string},
     * }>
     */
    private static function noticesOfTheLockout(): iterable
    {
        yield 'the account locked' => [
            self::lockout(static fn (SymfonyAccountLockedEmailSender $sender, MailRecipient $to) => $sender->send($to)),
            ['Your ERPify account has been temporarily locked', 'Contact ' . MailBench::FROM . ' if you need help.'],
            [
                'Tu cuenta de ERPify se ha bloqueado temporalmente',
                'Contacta con ' . MailBench::FROM . ' si necesitas ayuda.',
            ],
        ];

        yield 'the account that was locked' => [
            self::lockout(
                static fn (SymfonyAccountLockedEmailSender $sender, MailRecipient $to) => $sender
                    ->sendPastLockNotice($to, null),
            ),
            ['Your ERPify account was temporarily locked', 'It is no longer locked.'],
            ['Tu cuenta de ERPify estuvo bloqueada temporalmente', 'Ya no está bloqueada.'],
        ];

        yield 'the account that was locked, and when' => [
            self::lockout(
                static fn (SymfonyAccountLockedEmailSender $sender, MailRecipient $to) => $sender
                    ->sendPastLockNotice($to, new DateTimeImmutable('2041-03-07T10:15:20+00:00')),
            ),
            ['Your ERPify account was temporarily locked', 'The latest lock was on 2041-03-07 10:15 UTC.'],
            ['Tu cuenta de ERPify estuvo bloqueada temporalmente', 'El último bloqueo fue el 2041-03-07 10:15 UTC.'],
        ];

        yield 'the account that was locked, and what to do' => [
            self::lockout(
                static fn (SymfonyAccountLockedEmailSender $sender, MailRecipient $to) => $sender
                    ->sendPastLockNotice($to, null),
            ),
            ['Your ERPify account was temporarily locked', 'If this was not you: sign in, review your active sessions'],
            ['Tu cuenta de ERPify estuvo bloqueada temporalmente', 'Si no has sido tú: inicia sesión, revisa tus'],
        ];
    }

    /**
     * @return iterable<string, array{
     *     Closure(CapturingMailer, MailLocale, MailRecipient): void,
     *     array{string, string},
     *     array{string, string},
     * }>
     */
    private static function alertsOfTheLockout(): iterable
    {
        yield 'the administrator account locked, at an instant not known' => [
            self::lockout(
                static fn (SymfonyAccountLockedEmailSender $sender, MailRecipient $to) => $sender
                    ->sendAdministratorAlert($to, 2, null),
            ),
            ['An ERPify administrator account was temporarily locked', 'This alert stands for 2 lockouts.'],
            [
                'Una cuenta de administrador de ERPify se ha bloqueado temporalmente',
                'Este aviso corresponde a 2 bloqueos.',
            ],
        ];

        yield 'the administrator account locked' => [
            self::lockout(
                static fn (SymfonyAccountLockedEmailSender $sender, MailRecipient $to) => $sender
                    ->sendAdministratorAlert($to, 2, new DateTimeImmutable('2041-03-07T10:15:20+00:00')),
            ),
            [
                'An ERPify administrator account was temporarily locked',
                'A lock does not mean anyone signed in, and it lifts on its own after a short period.',
            ],
            [
                'Una cuenta de administrador de ERPify se ha bloqueado temporalmente',
                'Un bloqueo no significa que alguien haya iniciado sesión',
            ],
        ];

        $repeated = [
            1 => ['stands for one lockout, on 2041-', 'corresponde a un bloqueo, del 2041-'],
            2 => ['stands for 2 lockouts, the latest on 2041-', 'corresponde a 2 bloqueos, el más reciente del 2041-'],
        ];

        foreach ($repeated as $lockouts => [$english, $spanish]) {
            yield \sprintf('the administrator account locked, times: %d', $lockouts) => [
                self::lockout(
                    static fn (SymfonyAccountLockedEmailSender $sender, MailRecipient $to) => $sender
                        ->sendAdministratorAlert($to, $lockouts, new DateTimeImmutable('2041-03-07T10:15:20+00:00')),
                ),
                ['An ERPify administrator account was temporarily locked', $english . '03-07 10:15 UTC.'],
                ['Una cuenta de administrador de ERPify se ha bloqueado temporalmente', $spanish . '03-07 10:15 UTC.'],
            ];
        }
    }

    /**
     * @return iterable<string, array{
     *     Closure(CapturingMailer, MailLocale, MailRecipient): void,
     *     array{string, string},
     *     array{string, string},
     * }>
     */
    private static function noticesOfTheSecondStep(): iterable
    {
        $contact = MailBench::FROM;

        yield 'the second step locked' => [
            self::notice(static fn (SymfonySecondStepNoticeEmailSender $s, MailRecipient $to) => $s
                ->sendLockNotice($to)),
            ['Two-step verification is locked on your ERPify account', "Contact {$contact} to unlock the second step"],
            [
                'La verificación en dos pasos está bloqueada en tu cuenta de ERPify',
                "Contacta con {$contact} para desbloquear el segundo paso",
            ],
        ];

        yield 'the second step locked and lifted' => [
            self::notice(
                static fn (SymfonySecondStepNoticeEmailSender $s, MailRecipient $to) => $s->sendLiftedLockNotice($to),
            ),
            [
                'Two-step verification locked on your ERPify account',
                "Change your password in My profile, and contact {$contact}.",
            ],
            [
                'La verificación en dos pasos se bloqueó en tu cuenta de ERPify',
                "Cambia tu contraseña en Mi perfil y contacta con {$contact}.",
            ],
        ];

        yield 'an administrator second step locked' => [
            self::notice(
                static fn (SymfonySecondStepNoticeEmailSender $s, MailRecipient $to) => $s->sendAdministratorAlert($to),
            ),
            [
                'Two-step verification locked on an ERPify administrator account',
                'Look for this alert in the Audit Logs',
            ],
            [
                'La verificación en dos pasos se ha bloqueado en una cuenta de administrador de ERPify',
                'Busca este aviso en los Registros de auditoría',
            ],
        ];

        yield 'the wrong codes cleared' => [
            self::notice(
                static fn (SymfonySecondStepNoticeEmailSender $s, MailRecipient $to) => $s
                    ->sendClearedFailuresNotice($to),
            ),
            [
                'Wrong verification codes were entered on your ERPify account',
                "Change it in My profile, and contact {$contact}.",
            ],
            [
                'Se han introducido códigos de verificación incorrectos en tu cuenta de ERPify',
                "Cámbiala en Mi perfil y contacta con {$contact}.",
            ],
        ];
    }

    /**
     * @return iterable<string, array{
     *     Closure(CapturingMailer, MailLocale, MailRecipient): void,
     *     array{string, string},
     *     array{string, string},
     * }>
     */
    private static function noticesOfTheRecoveryCodes(): iterable
    {
        yield 'one recovery code used' => [
            self::notice(
                static fn (SymfonySecondStepNoticeEmailSender $s, MailRecipient $to) => $s
                    ->sendRecoveryCodeUsedNotice($to, 1),
            ),
            [
                'A recovery code was used on your ERPify account',
                'One recovery code of your ERPify two-step verification was used. No used code works again.',
            ],
            [
                'Se ha usado un código de recuperación en tu cuenta de ERPify',
                'Se ha usado un código de recuperación de tu verificación en dos pasos de ERPify. Un código usado no',
            ],
        ];

        yield 'several recovery codes used' => [
            self::notice(
                static fn (SymfonySecondStepNoticeEmailSender $s, MailRecipient $to) => $s
                    ->sendRecoveryCodeUsedNotice($to, 3),
            ),
            ['Recovery codes were used on your ERPify account', '3 recovery codes of your ERPify two-step'],
            ['Se han usado códigos de recuperación en tu cuenta de ERPify', 'Se han usado 3 códigos de recuperación'],
        ];

        yield 'the recovery codes replaced' => [
            self::notice(
                static fn (SymfonySecondStepNoticeEmailSender $s, MailRecipient $to) => $s
                    ->sendRecoveryCodesReplacedNotice($to),
            ),
            ['Your ERPify recovery codes were replaced', 'someone holds your password and a code of your'],
            [
                'Tus códigos de recuperación de ERPify se han sustituido',
                'alguien tiene tu contraseña y un código de tu segundo factor',
            ],
        ];
    }

    /**
     * @return iterable<string, array{
     *     Closure(CapturingMailer, MailLocale, MailRecipient): void,
     *     array{string, string},
     *     array{string, string},
     * }>
     */
    private static function noticesOfTheSecondFactor(): iterable
    {
        $contact = MailBench::FROM;

        yield 'the second factor disabled, with what it owed' => [
            self::notice(
                static fn (SymfonySecondStepNoticeEmailSender $s, MailRecipient $to) => $s
                    ->sendFactorDisabledNotice($to, new UntoldSecondStepFacts(2, 4, false)),
            ),
            [
                'Two-step verification was turned off on your ERPify account',
                'Before that: 2 recovery codes of your ERPify two-step verification were used. Before that, several',
            ],
            [
                'La verificación en dos pasos se ha desactivado en tu cuenta de ERPify',
                'Antes de eso, se usaron 2 códigos de recuperación de tu verificación en dos pasos de ERPify. Antes',
            ],
        ];

        yield 'the second factor reset while locked' => [
            self::notice(
                static fn (SymfonySecondStepNoticeEmailSender $s, MailRecipient $to) => $s
                    ->sendFactorResetNotice($to, new UntoldSecondStepFacts(0, 0, true, true)),
            ),
            ['Two-step verification was reset on your ERPify account', "password now, and contact {$contact}."],
            [
                'La verificación en dos pasos se ha restablecido en tu cuenta de ERPify',
                "Cambia tu contraseña ahora y contacta con {$contact}.",
            ],
        ];

        yield 'the second factor reset with a lock untold' => [
            self::notice(
                static fn (SymfonySecondStepNoticeEmailSender $s, MailRecipient $to) => $s
                    ->sendFactorResetNotice($to, new UntoldSecondStepFacts(0, 0, true)),
            ),
            ['Two-step verification was reset on your ERPify account', 'If you did not ask for this, change your'],
            ['La verificación en dos pasos se ha restablecido en tu cuenta de ERPify', 'Si no lo has pedido tú,'],
        ];

        yield 'an administrator second factor reset' => [
            self::notice(
                static fn (SymfonySecondStepNoticeEmailSender $s, MailRecipient $to) => $s
                    ->sendFactorResetAdministratorAlert($to),
            ),
            [
                'Two-step verification reset on an ERPify administrator account',
                'look for this alert in the Audit Logs',
            ],
            [
                'La verificación en dos pasos se ha restablecido en una cuenta de administrador de ERPify',
                'busca este aviso en los Registros de auditoría',
            ],
        ];
    }

    /**
     * @param Closure(SymfonyAccountLockedEmailSender, MailRecipient): void $act
     *
     * @return Closure(CapturingMailer, MailLocale, MailRecipient): void
     */
    private static function lockout(Closure $act): Closure
    {
        return static function (CapturingMailer $mailer, MailLocale $locale, MailRecipient $to) use ($act): void {
            $act(new SymfonyAccountLockedEmailSender(MailBench::notices($mailer), MailBench::sender(), $locale), $to);
        };
    }

    /**
     * @param Closure(SymfonySecondStepNoticeEmailSender, MailRecipient): void $act
     *
     * @return Closure(CapturingMailer, MailLocale, MailRecipient): void
     */
    private static function notice(Closure $act): Closure
    {
        return static function (CapturingMailer $mailer, MailLocale $locale, MailRecipient $to) use ($act): void {
            $sender = new SymfonySecondStepNoticeEmailSender(MailBench::notices($mailer), MailBench::sender(), $locale);
            $act($sender, $to);
        };
    }
}
