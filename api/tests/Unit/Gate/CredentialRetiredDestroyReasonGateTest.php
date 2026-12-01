<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Gate;

use Erpify\Shared\Crypto\Domain\DestroyReason;
use Erpify\Tests\Support\ApiSourceFiles;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Pins WHO may label a destroyed key `credential-retired`. The subject-erasure reconciler leaves such a tombstone on a
 * second-factor scope out of its reconciliation, because a disable or a reset erased nobody; so a destroy labelled
 * that way anywhere else would hide a real erasure from the one control that notices an unanswered tombstone, for
 * ever, since the first label written is kept. The set is the disable, the administrative reset, and the reconciler,
 * which only reads the label.
 *
 * Read as tokens over every `.php` under `api/src` (`DestroyReason`, `::`, `CredentialRetired`, comments and strings
 * excluded), so a docblock naming the case is no reference. **A green does not prove** that a pinned writer passes the
 * label only on a second-factor scope, nor anything about a reference through an alias (`use … DestroyReason as R`),
 * a variable holding the case, `DestroyReason::from('credential-retired')`, or a destroy issued outside `api/src`.
 *
 * @internal
 */
#[CoversNothing]
final class CredentialRetiredDestroyReasonGateTest extends TestCase
{
    /**
     * @var list<string> files under `api/src` that reference the case, relative and sorted
     */
    private const array REFERENCES = [
        'Iam/Identity/Application/DisableTotpFactor.php',
        'Iam/Identity/Application/ResetSecondFactor.php',
        'Shared/Audit/Infrastructure/Persistence/DbalSubjectErasureReconciler.php',
    ];

    #[Test]
    public function onlyTheDisableTheResetAndTheReconcilerNameTheRetiredLabel(): void
    {
        $this->assertSame(self::REFERENCES, $this->filesReferencing('CredentialRetired'));
    }

    /**
     * The sweep must reach the tree it judges: the erasure label is referenced by the identity erasure among others.
     */
    #[Test]
    public function theSweepReachesTheErasureLabelToo(): void
    {
        $this->assertContains(
            'Iam/Identity/Application/EraseIdentitySubject.php',
            $this->filesReferencing('Erasure'),
        );
    }

    #[Test]
    public function aReferenceIsReadFromTokensAndNotFromText(): void
    {
        $this->assertTrue(
            $this->references('<?php $k->destroy($s, DestroyReason::CredentialRetired);', 'CredentialRetired'),
        );
        $this->assertTrue($this->references('<?php DestroyReason :: CredentialRetired;', 'CredentialRetired'));
        $this->assertTrue($this->references(
            '<?php \\' . DestroyReason::class . '::CredentialRetired;',
            'CredentialRetired',
        ));
        $this->assertFalse($this->references('<?php // DestroyReason::CredentialRetired', 'CredentialRetired'));
        $this->assertFalse($this->references("<?php \$x = 'DestroyReason::CredentialRetired';", 'CredentialRetired'));
        $this->assertFalse($this->references('<?php DestroyReason::Erasure;', 'CredentialRetired'));
    }

    /**
     * @return list<string>
     */
    private function filesReferencing(string $case): array
    {
        $root = ApiSourceFiles::root() . '/';
        $found = [];

        foreach (ApiSourceFiles::phpFiles() as $file) {
            $source = (string) \file_get_contents($file->getPathname());

            if (\str_contains($source, $case) && $this->references($source, $case)) {
                $found[] = \substr($file->getPathname(), \strlen($root));
            }
        }

        \sort($found);

        return $found;
    }

    private function references(string $source, string $case): bool
    {
        $tokens = \array_values(\array_filter(
            \token_get_all($source),
            static fn (array|string $token): bool => !\is_array($token)
                || !\in_array($token[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true),
        ));

        return \array_any(
            $tokens,
            fn (array|string $token, int $index): bool => $this->namesDestroyReason($token)
                && $this->isDoubleColon($tokens[$index + 1] ?? null)
                && $this->isName($tokens[$index + 2] ?? null, $case),
        );
    }

    /**
     * @param array{0: int, 1: string, 2: int}|string $token
     */
    private function namesDestroyReason(array|string $token): bool
    {
        if (!\is_array($token)) {
            return false;
        }

        return match ($token[0]) {
            T_STRING => 'DestroyReason' === $token[1],
            T_NAME_FULLY_QUALIFIED, T_NAME_QUALIFIED => \str_ends_with($token[1], '\DestroyReason'),
            default => false,
        };
    }

    /**
     * @param array{0: int, 1: string, 2: int}|string|null $token
     */
    private function isDoubleColon(array|string|null $token): bool
    {
        return \is_array($token) && T_DOUBLE_COLON === $token[0];
    }

    /**
     * @param array{0: int, 1: string, 2: int}|string|null $token
     */
    private function isName(array|string|null $token, string $name): bool
    {
        return \is_array($token) && T_STRING === $token[0] && $name === $token[1];
    }
}
