<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Gate;

use Erpify\Shared\I18n\Domain\Locale;
use Erpify\Shared\Mailer\Application\MailPhrase;
use Erpify\Shared\Mailer\Application\MailWording;
use Erpify\Tests\Support\Dig;
use Erpify\Tests\Support\RepositoryRoot;
use Erpify\Tests\Unit\Shared\Mailer\Infrastructure\MailBench;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * A mail that tells its reader to do something calls it what the screen or the button that does it is called, in both
 * languages, and that screen is reachable from where the mail sends them: the sign-in page for a reader who may be
 * signed out, the account pages for one the mail addresses as still signed in.
 *
 * What a green does not prove: that the step is open to this reader's account — a second step that is locked refuses
 * a password change whatever the page shows — nor a link whose target is built another way than the ones read here.
 *
 * @internal
 */
#[CoversNothing]
final class MailNamedStepsGateTest extends TestCase
{
    private const string SIGN_IN = 'pwa/src/app/(auth)/_components/LoginForm.tsx';

    private const string PROFILE = 'pwa/src/app/backoffice/profile/_components/ProfileView.tsx';

    private const string SESSIONS = 'pwa/src/context/shared/access/infrastructure/ui/MySessions.tsx';

    private const string MENU = 'pwa/src/app/backoffice/_lib/backofficeMenu.ts';

    /**
     * @param string                $phrase the sentence that names the step
     * @param array{string, string} $label  what the client calls it: a catalogue, then a key in it
     * @param string                $screen the file that draws that label
     * @param array{string, string} $door   the file the reader finds the way in from, and how it spells the way in
     */
    #[Test]
    #[DataProvider('provideAStepIsNamedAsItsScreenIsAndCanBeReachedCases')]
    public function aStepIsNamedAsItsScreenIsAndCanBeReached(
        Locale $locale,
        string $phrase,
        array $label,
        string $screen,
        array $door,
    ): void {
        [$catalogue, $key] = $label;

        $this->assertStringContainsString(
            \mb_strtolower($this->labelOf($locale, $catalogue, $key)),
            \mb_strtolower($this->sentence($locale, $phrase)),
        );
        $this->assertStringContainsString("t(\"{$key}\")", $this->read($screen));
        $this->assertStringContainsString($door[1], $this->read($door[0]));
    }

    /**
     * @return iterable<string, array{
     *     Locale,
     *     string,
     *     array{string, string},
     *     string,
     *     array{string, string},
     * }>
     */
    public static function provideAStepIsNamedAsItsScreenIsAndCanBeReachedCases(): iterable
    {
        foreach (Locale::cases() as $locale) {
            yield $locale->value . ': a changed password, by the recovery secret' => [
                $locale, 'password_changed.guidance', ['auth', 'redeem.title'],
                'pwa/src/app/(auth)/_components/RecoveryRedeemForm.tsx',
                [self::SIGN_IN, 'href={safeHref(Routes.RECOVERY)}'],
            ];

            yield $locale->value . ': a changed password, by a reset' => [
                $locale, 'password_changed.guidance', ['auth', 'forgot.title'],
                'pwa/src/app/(auth)/_components/ForgotPasswordForm.tsx',
                [self::SIGN_IN, 'href={safeHref(Routes.FORGOT_PASSWORD)}'],
            ];

            yield $locale->value . ': a locked account, the active sessions' => [
                $locale, 'account_locked.guidance', ['profile', 'sessions.active'], self::SESSIONS,
                [self::MENU, 'path: `${Routes.PROFILE}/sessions`'],
            ];

            yield $locale->value . ': a locked account, the other devices signed out' => [
                $locale, 'account_locked.guidance', ['profile', 'sessions.revoke'], self::SESSIONS,
                ['pwa/src/app/backoffice/profile/sessions/page.tsx', '<MySessions'],
            ];

            yield $locale->value . ': a locked account, the password changed in the profile' => [
                $locale, 'account_locked.guidance', ['profile', 'title'], self::PROFILE,
                [self::MENU, 'path: Routes.PROFILE'],
            ];
        }
    }

    /** The page both ways back are on is called what the client calls it elsewhere. */
    #[Test]
    #[DataProvider('provideTheSignInPageIsNamedAsTheClientNamesItCases')]
    public function theSignInPageIsNamedAsTheClientNamesIt(Locale $locale, string $name): void
    {
        $this->assertStringContainsString($name, $this->sentence($locale, 'password_changed.guidance'));
        $this->assertStringContainsString($name, $this->labelOf($locale, 'auth', 'wall.signInHint'));
    }

    /**
     * @return iterable<string, array{Locale, string}>
     */
    public static function provideTheSignInPageIsNamedAsTheClientNamesItCases(): iterable
    {
        yield 'en' => [Locale::EN, 'the sign-in page'];
        yield 'es' => [Locale::ES, 'la página de inicio de sesión'];
    }

    /** The profile holds the password change and the second step, and each public page draws the form named here. */
    #[Test]
    public function theScreensAreOnThePagesTheirRoutesOpen(): void
    {
        $profile = $this->read(self::PROFILE);

        $this->assertStringContainsString('<ChangePasswordForm', $profile);
        $this->assertStringContainsString('<SecondFactorPanel', $profile);
        $this->assertStringContainsString('<ProfileView', $this->read('pwa/src/app/backoffice/profile/page.tsx'));
        $this->assertStringContainsString(
            '<ForgotPasswordForm',
            $this->read('pwa/src/app/(auth)/forgot-password/page.tsx'),
        );
        $this->assertStringContainsString('<RecoveryRedeemForm', $this->read('pwa/src/app/(auth)/recovery/page.tsx'));
    }

    private function sentence(Locale $locale, string $phrase): string
    {
        $mail = (new MailWording(MailBench::catalogue(), new NullLogger()))
            ->word(['step' => new MailPhrase($phrase)], $locale)
        ;
        $this->assertSame($locale, $mail->locale);

        return $mail->text('step');
    }

    private function labelOf(Locale $locale, string $catalogue, string $key): string
    {
        $labels = $this->read(\sprintf('pwa/messages/%s/%s.json', $locale->value, $catalogue));

        return Dig::string(\json_decode($labels, true, flags: JSON_THROW_ON_ERROR), ...\explode('.', $key));
    }

    private function read(string $path): string
    {
        $root = RepositoryRoot::path();
        $this->assertNotNull($root, 'the repository root is not mounted, so no screen can be read');
        $this->assertFileExists($root . '/' . $path);
        $contents = \file_get_contents($root . '/' . $path);
        $this->assertIsString($contents);

        return $contents;
    }
}
