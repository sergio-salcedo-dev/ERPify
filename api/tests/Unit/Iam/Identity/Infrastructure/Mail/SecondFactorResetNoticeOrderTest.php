<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Iam\Identity\Infrastructure\Mail;

use Erpify\Iam\Identity\Application\UntoldSecondStepFacts;
use Erpify\Iam\Identity\Domain\MailRecipient;
use Erpify\Iam\Identity\Infrastructure\Mail\SymfonySecondStepNoticeEmailSender;
use Erpify\Shared\I18n\Domain\Locale;
use Erpify\Tests\Unit\Shared\Mailer\Infrastructure\CapturingMailer;
use Erpify\Tests\Unit\Shared\Mailer\Infrastructure\MailBench;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
#[CoversClass(SymfonySecondStepNoticeEmailSender::class)]
final class SecondFactorResetNoticeOrderTest extends TestCase
{
    private const string PERSON = '0190b0d2-7a51-7a30-9d1c-0f4f5a6b7c8d';

    /**
     * What was owed says "before that", and the only thing it can mean is the reset, so nothing stands between them.
     */
    #[DataProvider('provideTheResetNoticeTellsTheFactsBeforeWhatToDoCases')]
    public function testTheResetNoticeTellsTheFactsBeforeWhatToDo(
        Locale $locale,
        UntoldSecondStepFacts $untold,
        string $paragraph,
    ): void {
        $mailer = new CapturingMailer();
        (new SymfonySecondStepNoticeEmailSender(
            MailBench::notices($mailer),
            MailBench::sender(),
            MailBench::locale($locale),
        ))->sendFactorResetNotice(new MailRecipient(self::PERSON, 'reader@erpify.test'), $untold);

        $this->assertSame($paragraph, \explode("\n\n", (string) $mailer->lastEmail?->getTextBody())[0]);
        $this->assertStringContainsString('>' . $paragraph . '</p>', (string) $mailer->lastEmail?->getHtmlBody());
    }

    /**
     * @return iterable<string, array{Locale, UntoldSecondStepFacts, string}>
     */
    public static function provideTheResetNoticeTellsTheFactsBeforeWhatToDoCases(): iterable
    {
        $locked = new UntoldSecondStepFacts(2, 0, true, true);
        $lifted = new UntoldSecondStepFacts(1, 0, true);

        $english = 'Two-step verification on your ERPify account was reset, its recovery codes with it, and every '
            . 'session signed in to the account was ended. Before that: %s Turn two-step verification on again in '
            . 'My profile the next time you sign in.';
        $spanish = 'La verificación en dos pasos de tu cuenta de ERPify se ha restablecido y, con ella, sus códigos '
            . 'de recuperación, y se han cerrado todas las sesiones iniciadas en la cuenta. Antes de eso, %s Vuelve a '
            . 'activar la verificación en dos pasos en Mi perfil la próxima vez que inicies sesión.';

        yield 'locked when reset, en' => [Locale::EN, $locked, \sprintf(
            $english,
            '2 recovery codes of your ERPify two-step verification were used. Its second step was locked after '
            . 'repeated wrong verification codes, so someone else very likely knows your password.',
        )];
        yield 'locked when reset, es' => [Locale::ES, $locked, \sprintf(
            $spanish,
            'se usaron 2 códigos de recuperación de tu verificación en dos pasos de ERPify. El segundo paso de tu '
            . 'cuenta estaba bloqueado tras varios códigos de verificación incorrectos, así que es muy probable que '
            . 'alguien más conozca tu contraseña.',
        )];
        yield 'a lock untold, en' => [Locale::EN, $lifted, \sprintf(
            $english,
            'one recovery code of your ERPify two-step verification was used. Before that, its second step had '
            . 'locked after repeated wrong verification codes.',
        )];
        yield 'a lock untold, es' => [Locale::ES, $lifted, \sprintf(
            $spanish,
            'se usó un código de recuperación de tu verificación en dos pasos de ERPify. Antes de eso, el segundo '
            . 'paso de tu cuenta se había bloqueado tras varios códigos de verificación incorrectos.',
        )];
    }
}
