<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Gate;

use Erpify\Iam\Session\Infrastructure\Security\SessionCookieLeavesOnPurpose;
use Erpify\Tests\Support\ApiSourceFiles;
use Erpify\Tests\Support\PhpSource;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

/**
 * Whoever replaces or ends the native session has to say so ({@see SessionCookieLeavesOnPurpose}): undeclared, the new
 * cookie is held back and the browser goes on with one that opens nothing.
 *
 * A listener of the sign-in is covered, because the sign-in declares itself. Everybody else declares it, or is on the
 * list below with the reason why it does not.
 *
 * **What a green does not prove:** that the declaration is reached before the answer leaves, or that a listed reason is
 * true. It reads the names of the two calls, so a session changed through the storage or by the framework is not seen.
 *
 * @internal
 */
#[CoversNothing]
final class SessionChangeDeclarationGateTest extends TestCase
{
    private const array UNDECLARED = [
        'Iam/Identity/Infrastructure/Http/RedeemRecoverySecretController.php' => 'undoes a sign-in, which declared it',
        'Iam/Session/Infrastructure/Security/SessionAdmissionGate.php' => 'a refusal: its cookie may not leave',
    ];

    #[Test]
    public function whoeverChangesTheSessionSaysSo(): void
    {
        $changing = 0;
        $undeclared = [];

        foreach (ApiSourceFiles::phpFiles() as $file) {
            $source = PhpSource::withoutComments((string) \file_get_contents($file->getPathname()));

            if (!self::changesTheSession($source)) {
                continue;
            }

            ++$changing;

            if (!self::saysSo($source)) {
                $undeclared[] = \substr($file->getPathname(), \strlen(ApiSourceFiles::root()) + 1);
            }
        }

        \sort($undeclared);
        $this->assertGreaterThanOrEqual(7, $changing, 'the changes of session were not found');
        $this->assertSame(\array_keys(self::UNDECLARED), $undeclared);
    }

    #[Test]
    #[TestWith(['$request->getSession()->migrate(true);', false])]
    #[TestWith(['$session?->invalidate();', false])]
    #[TestWith(['SessionCookieLeavesOnPurpose::declare($request); $request->getSession()->migrate(true);', true])]
    #[TestWith(['function on(LoginSuccessEvent $event) { $event->getRequest()->getSession()->invalidate(); }', true])]
    public function itFindsAChangeThatDoesNotSaySo(string $source, bool $declared): void
    {
        $this->assertTrue(self::changesTheSession($source));
        $this->assertSame($declared, self::saysSo($source));
    }

    private static function changesTheSession(string $source): bool
    {
        return 1 === \preg_match('/->\s*(?:migrate|invalidate)\s*\(/', $source);
    }

    private static function saysSo(string $source): bool
    {
        return \str_contains($source, 'SessionCookieLeavesOnPurpose::declare(')
            || 1 === \preg_match('/\bLoginSuccessEvent \$/', $source);
    }
}
