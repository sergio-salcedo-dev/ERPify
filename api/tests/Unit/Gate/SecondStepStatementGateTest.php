<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Gate;

use Erpify\Iam\Identity\Application\SecondStep;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/**
 * Pins WHO may state a second step. A `SecondStep` statement is what a programmatic login carries into
 * `Security::login()`, and `SecondStepLoginGate` lets a login through on a statement alone; so a statement is a
 * capability, and the place that mints one is where it must be true. `SecondStep::accepted(` is minted only where a
 * code was matched and counted (the two provers and the enrolment confirmation, which matches its own code), and
 * `SecondStep::notRequired(` only where it was decided (the two provers) or cannot be otherwise (the invitation's
 * acceptance: an `INVITED` identity holds no factor). A new call site anywhere else — an adapter stating "accepted"
 * on a hunch — reds here, in both directions, so a site that disappears reds too.
 *
 * Read with `token_get_all`, so a call in a comment or a string does not count. **A green proves less than it
 * reads:** a call through an alias (`use … SecondStep as S`), a variable class name or reflection is not seen, nor
 * a statement built by some other means — the constructor is private, so there is no other means short of those.
 * The `ReauthenticateDevice` backstop and the mint-time re-check are what hold the line behind this pin.
 *
 * @internal
 */
#[CoversNothing]
final class SecondStepStatementGateTest extends TestCase
{
    private const string SRC = __DIR__ . '/../../../src';

    /** The tree holds far more PHP than this; a narrowed walk would otherwise pass over an empty universe. */
    private const int MIN_FILES = 900;

    private const array ACCEPTED_SITES = [
        'Iam/Identity/Application/ConfirmTotpFactor.php',
        'Iam/Identity/Application/ProveCurrentPassword.php',
        'Iam/Identity/Application/ProveSecondStepAtSignIn.php',
    ];

    private const array NOT_REQUIRED_SITES = [
        'Iam/Identity/Application/ProveCurrentPassword.php',
        'Iam/Identity/Application/ProveSecondStepAtSignIn.php',
        'Iam/Invitation/Infrastructure/Http/AcceptInvitationController.php',
    ];

    #[Test]
    public function anAcceptedStatementIsMintedOnlyWhereACodeWasMatched(): void
    {
        $this->assertSame(self::ACCEPTED_SITES, $this->sitesOf('accepted'));
    }

    #[Test]
    public function aNotRequiredStatementIsMintedOnlyWhereItWasDecided(): void
    {
        $this->assertSame(self::NOT_REQUIRED_SITES, $this->sitesOf('notRequired'));
    }

    /**
     * The engine finds a planted call, in each spelling the tokenizer produces, and ignores one in a comment or a
     * string: without this a matcher that matched nothing would hold both pins above green over an empty set.
     */
    #[Test]
    public function theReaderFindsACallAndIgnoresAMention(): void
    {
        $this->assertTrue($this->calls('<?php SecondStep::accepted($id);', 'accepted'));
        $this->assertTrue($this->calls('<?php ' . SecondStep::class . '::accepted($id);', 'accepted'));
        $this->assertTrue($this->calls('<?php SecondStep :: notRequired ($id);', 'notRequired'));
        $this->assertFalse($this->calls('<?php // SecondStep::accepted($id);', 'accepted'));
        $this->assertFalse($this->calls('<?php $x = "SecondStep::accepted($id)";', 'accepted'));
        $this->assertFalse($this->calls('<?php SecondStep::accepted;', 'accepted'), 'a constant read is no call');
        $this->assertFalse($this->calls('<?php OtherStep::accepted($id);', 'accepted'));
    }

    /**
     * @return list<string> the files under `src/` that call `SecondStep::<method>(`, relative and sorted
     */
    private function sitesOf(string $method): array
    {
        $root = \realpath(self::SRC);
        $this->assertIsString($root, 'the source tree this gate reads has moved');

        $files = 0;
        $sites = [];

        /** @var SplFileInfo $file */
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root)) as $file) {
            if (!$file->isFile() || 'php' !== $file->getExtension()) {
                continue;
            }

            ++$files;

            if ($this->calls((string) \file_get_contents($file->getPathname()), $method)) {
                $sites[] = \substr($file->getPathname(), \strlen($root) + 1);
            }
        }

        $this->assertGreaterThan(self::MIN_FILES, $files, 'the walk reached too little of the tree to mean anything');
        \sort($sites);

        return $sites;
    }

    private function calls(string $source, string $method): bool
    {
        $tokens = \array_values(\array_filter(
            \token_get_all($source),
            static fn (array|string $token): bool => !\is_array($token)
                || !\in_array($token[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true),
        ));

        foreach (\array_keys($tokens) as $index) {
            if ($this->callsAt($tokens, $index, $method)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether the tokens from `$index` spell `SecondStep::<method>(`, comments and whitespace already removed.
     *
     * @param list<array{int, string, int}|string> $tokens
     */
    private function callsAt(array $tokens, int $index, string $method): bool
    {
        $class = $tokens[$index];
        $colons = $tokens[$index + 1] ?? null;
        $name = $tokens[$index + 2] ?? null;

        return \is_array($class) && $this->namesSecondStep($class)
            && \is_array($colons) && T_DOUBLE_COLON === $colons[0]
            && \is_array($name) && T_STRING === $name[0] && $method === $name[1]
            && '(' === ($tokens[$index + 3] ?? null);
    }

    /**
     * @param array{int, string, int} $token
     */
    private function namesSecondStep(array $token): bool
    {
        return match ($token[0]) {
            T_STRING => 'SecondStep' === $token[1],
            T_NAME_FULLY_QUALIFIED, T_NAME_QUALIFIED => \str_ends_with($token[1], '\SecondStep'),
            default => false,
        };
    }
}
