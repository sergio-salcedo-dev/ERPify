<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Gate;

use Erpify\Tests\Support\RepositoryRoot;
use PhpToken;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Static gate over the one statement every act that can take an administrator away waits on: the row of the
 * organization, locked `FOR NO KEY UPDATE`.
 *
 * The mode is what no verdict shows. A foreign key check takes `KEY SHARE` on the same row for every insert of the
 * organization, which `FOR NO KEY UPDATE` lets through and `FOR UPDATE` does not: with the second one, every sign-in,
 * upload and bank of the organization waits for a change of roles. A shared mode would let two of those acts in at
 * once.
 *
 * **What a green proves:** the statement keeps its mode and is the only lock on that table, and the members' set is
 * locked nowhere else. That a caller reaches it is `DoctrineActiveAdministratorDirectoryTest`'s, that the callers take
 * it before their own row is `AdministratorSetLockOrderTest`'s, and that two processes exclude each other through it is
 * `AdministratorsOfTwoOrganizationsRaceFunctionalTest`'s.
 *
 * @internal
 */
#[CoversNothing]
final class AdministratorSetLockStatementGateTest extends TestCase
{
    private const string REPOSITORY = '/api/src/Organization/Organization/Infrastructure/Persistence/Doctrine/'
        . 'DoctrineOrganizationRepository.php';

    private const string MEMBERSHIPS = '/api/src/Organization/Membership/Infrastructure/Persistence/Doctrine/'
        . 'DoctrineMembershipRepository.php';

    #[Test]
    public function theOrganizationIsHeldInTheModeThatLetsItsForeignKeysThrough(): void
    {
        $this->assertMatchesRegularExpression(
            "/'SELECT 1 FROM organization WHERE id = CAST\\(:id AS uuid\\) FOR NO KEY UPDATE'/",
            $this->source(self::REPOSITORY),
            'The row that serialises the changes to who administers an organization is no longer locked '
            . 'FOR NO KEY UPDATE. A stronger mode blocks every insert that names the organization; a weaker one lets '
            . 'two administrators be removed at once, each believing the other stays.',
        );
    }

    #[Test]
    public function theOrganizationIsLockedByOneStatement(): void
    {
        $this->assertSame(
            1,
            \preg_match_all(
                '/\bFOR\s+(?:NO\s+KEY\s+)?(?:UPDATE|SHARE)\b|PESSIMISTIC_/',
                $this->source(self::REPOSITORY),
            ),
            'The organization is locked by more than one statement, so two acts can hold different locks.',
        );
    }

    /**
     * A set of rows has to be locked in one agreed order, and whoever joins it is in nobody's set. One row has neither
     * problem, so a second lock over the members would bring both back.
     */
    #[Test]
    public function theSetOfAdministratorsIsReadAndNotLocked(): void
    {
        $source = $this->source(self::MEMBERSHIPS);
        $start = \strpos($source, 'function administratorsOf(');

        $this->assertIsInt($start, 'The read of who administers an organization has moved.');
        $method = \substr($source, $start, (int) \strpos($source, "\n    }", $start) - $start);

        $this->assertDoesNotMatchRegularExpression('/\bFOR\s+(?:NO\s+KEY\s+)?UPDATE\b|PESSIMISTIC_|LockMode/', $method);
    }

    private function source(string $file): string
    {
        $path = RepositoryRoot::path() . $file;
        $this->assertFileExists($path, 'The file this gate reads has moved; the gate is asserting nothing.');

        // Without its comments, which name the modes too, and with its line breaks.
        return \implode('', \array_map(
            static fn (PhpToken $token): string => $token->is([T_COMMENT, T_DOC_COMMENT]) ? '' : $token->text,
            PhpToken::tokenize((string) \file_get_contents($path)),
        ));
    }
}
