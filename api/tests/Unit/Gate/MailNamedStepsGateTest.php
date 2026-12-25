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
 * A mail that tells its reader to do something names it as the screen that does it does, in both languages, and that
 * screen is reachable from where the mail sends them: the sign-in page for a reader who may be signed out, the account
 * pages for one the mail addresses as still signed in.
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

    private const string CHANGE_PASSWORD = 'pwa/src/app/backoffice/profile/_components/ChangePasswordForm.tsx';

    /**
     * @param string $phrase the sentence that names the step
     * @param string $title  the screen's title, by its key in the client's `routes` messages
     * @param string $page   that screen
     * @param string $door   the file the reader finds the way in from
     * @param string $link   how that file spells the way in
     */
    #[Test]
    #[DataProvider('provideAStepIsNamedAsItsScreenIsAndCanBeReachedCases')]
    public function aStepIsNamedAsItsScreenIsAndCanBeReached(
        Locale $locale,
        string $phrase,
        string $title,
        string $page,
        string $door,
        string $link,
    ): void {
        $sentence = (new MailWording(MailBench::catalogue(), new NullLogger()))
            ->word(['step' => new MailPhrase($phrase)], $locale)
        ;
        $this->assertSame($locale, $sentence->locale);

        $titles = $this->read(\sprintf('pwa/messages/%s/routes.json', $locale->value));
        $label = Dig::string(\json_decode($titles, true, flags: JSON_THROW_ON_ERROR), $title);

        $this->assertStringContainsString(\mb_strtolower($label), \mb_strtolower($sentence->text('step')));
        $this->assertStringContainsString("t(\"{$title}\")", $this->read($page));
        $this->assertStringContainsString($link, $this->read($door));
    }

    /**
     * @return iterable<string, array{Locale, string, string, string, string, string}>
     */
    public static function provideAStepIsNamedAsItsScreenIsAndCanBeReachedCases(): iterable
    {
        foreach (Locale::cases() as $locale) {
            yield $locale->value . ': a changed password, by the recovery secret' => [
                $locale, 'password_changed.guidance', 'recovery',
                'pwa/src/app/(auth)/recovery/page.tsx', self::SIGN_IN, 'href={safeHref(Routes.RECOVERY)}',
            ];

            yield $locale->value . ': a changed password, by a reset' => [
                $locale, 'password_changed.guidance', 'forgotPassword',
                'pwa/src/app/(auth)/forgot-password/page.tsx', self::SIGN_IN, 'href={safeHref(Routes.FORGOT_PASSWORD)}',
            ];

            yield $locale->value . ': a locked account, the active sessions' => [
                $locale, 'account_locked.guidance', 'sessions',
                'pwa/src/app/backoffice/profile/sessions/page.tsx', self::CHANGE_PASSWORD,
                'href={safeHref(ACTIVE_SESSIONS_PATH)}',
            ];
        }
    }

    /** The step both mails end on, and the one the second-step notices give: it lives in the reader's own profile. */
    #[Test]
    public function theProfileHoldsThePasswordChangeAndTheSecondStep(): void
    {
        $profile = $this->read(self::PROFILE);

        $this->assertStringContainsString('<ChangePasswordForm', $profile);
        $this->assertStringContainsString('<SecondFactorPanel', $profile);
        $this->assertStringContainsString('<ProfileView', $this->read('pwa/src/app/backoffice/profile/page.tsx'));
        $this->assertStringContainsString(
            '<MySessions',
            $this->read('pwa/src/app/backoffice/profile/sessions/page.tsx'),
        );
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
