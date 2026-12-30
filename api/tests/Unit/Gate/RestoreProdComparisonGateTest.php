<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Gate;

use Erpify\Tests\Support\ProdBackupScriptTestCase;
use Erpify\Tests\Support\RestoresOverALiveDatabase;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;

/**
 * What `scripts/deploy/restore-prod.sh` says a restore let back in. That the real statement answers in this shape is
 * RestoreOverNewerSchemaGateTest's; when it cannot be asked, RestoreProdLiveStateGateTest's.
 *
 * **What a green does not prove.** That the commands it prints do what they say: each has its own tests.
 *
 * @internal
 *
 * @SuppressWarnings("PHPMD.TooManyPublicMethods") one method per kind of act undone
 */
#[CoversNothing]
final class RestoreProdComparisonGateTest extends ProdBackupScriptTestCase
{
    use RestoresOverALiveDatabase;

    private const string INVITATION = '019b0000-0000-7000-8000-0000000000e1';

    private const string OF_THE_FIRST = ' --organization=' . self::FIRST;

    #[Test]
    public function anAccountErasedSinceIsBackAndLosesItsAdministrationFirst(): void
    {
        $said = $this->saidOf([], [
            'account ' . self::PERSON . ' ACTIVE',
            'membership ' . self::PERSON . ' ' . self::FIRST . ' ACTIVE ADMIN,VIEWER',
        ]);

        $this->assertSame([
            'identity:membership:demote ' . self::PERSON . self::OF_THE_FIRST,
            'identity:gdpr:erase-subject ' . self::PERSON,
        ], $said);
    }

    #[Test]
    public function aMembershipRemovedSinceIsRemovedAgainAndTheAccountStays(): void
    {
        $elsewhere = [
            'account ' . self::PERSON . ' ACTIVE',
            'membership ' . self::PERSON . ' ' . self::SECOND . ' ACTIVE VIEWER',
        ];

        $said = $this->saidOf(
            $elsewhere,
            [...$elsewhere, 'membership ' . self::PERSON . ' ' . self::FIRST . ' ACTIVE VIEWER'],
        );

        $this->assertSame(['identity:membership:remove ' . self::PERSON . self::OF_THE_FIRST], $said);
    }

    /**
     * The backup knows nothing of where the person went afterwards, so the removal alone would erase the account.
     */
    #[Test]
    public function whereAPersonRemovedSinceWorksTodayIsSaidBesideTheRemoval(): void
    {
        $said = $this->saidOf([
            'account ' . self::PERSON . ' ACTIVE',
            'membership ' . self::PERSON . ' ' . self::SECOND . ' ACTIVE EDITOR,VIEWER',
        ], [
            'account ' . self::PERSON . ' ACTIVE',
            'membership ' . self::PERSON . ' ' . self::FIRST . ' ACTIVE VIEWER',
        ]);

        $this->assertSame([
            'identity:membership:remove ' . self::PERSON . self::OF_THE_FIRST,
            'joined since: iam:invitation:create --organization=' . self::SECOND . ', as EDITOR,VIEWER',
        ], $said);
        $this->assertStringContainsString('wait until they accept before you remove them', $this->list());
    }

    /**
     * @param list<string> $said
     */
    #[Test]
    #[DataProvider('provideAMemberWhoseStandingDiffersIsSaidCases')]
    public function aMemberWhoseStandingDiffersIsSaid(string $before, string $after, array $said): void
    {
        $membership = 'membership ' . self::PERSON . ' ' . self::FIRST . ' ';
        $account = 'account ' . self::PERSON . ' ACTIVE';

        $this->assertSame($said, $this->saidOf([$account, $membership . $before], [$account, $membership . $after]));
    }

    /**
     * @return iterable<string, array{string, string, list<string>}>
     */
    public static function provideAMemberWhoseStandingDiffersIsSaidCases(): iterable
    {
        $demotion = 'identity:membership:demote ' . self::PERSON . self::OF_THE_FIRST;
        $page = self::PERSON . ' in ' . self::FIRST . ': was ';

        yield 'suspended since' => ['SUSPENDED VIEWER', 'ACTIVE VIEWER', [$page . 'SUSPENDED, VIEWER']];
        yield 'reinstated since' => ['ACTIVE VIEWER', 'SUSPENDED VIEWER', [$page . 'ACTIVE, VIEWER']];
        yield 'demoted to what the command leaves' => ['ACTIVE VIEWER', 'ACTIVE ADMIN', [$demotion]];
        yield 'demoted, and more' => [
            'SUSPENDED EDITOR',
            'ACTIVE ADMIN,VIEWER',
            [$demotion, $page . 'SUSPENDED, EDITOR'],
        ];
        yield 'made an administrator since' => ['ACTIVE ADMIN', 'ACTIVE VIEWER', [$page . 'ACTIVE, ADMIN']];
        yield 'the same' => ['SUSPENDED EDITOR,VIEWER', 'SUSPENDED EDITOR,VIEWER', []];
    }

    #[Test]
    public function anAccountWhoseStateDiffersIsSaid(): void
    {
        $this->assertSame(
            [self::PERSON . ': was DEACTIVATED, is ACTIVE'],
            $this->saidOf(['account ' . self::PERSON . ' DEACTIVATED'], ['account ' . self::PERSON . ' ACTIVE']),
        );
    }

    #[Test]
    #[DataProvider('provideAnInvitationWhoseLinkWorksAgainIsSaidCases')]
    public function anInvitationWhoseLinkWorksAgainIsSaid(?string $before, string $after, ?string $heading): void
    {
        $invitation = 'invitation ' . self::INVITATION . ' ' . self::FIRST . ' ';

        $said = $this->saidOf(null === $before ? [] : [$invitation . $before], [$invitation . $after]);

        $command = 'iam:invitation:revoke ' . self::INVITATION . self::OF_THE_FIRST;
        $this->assertSame(null === $heading ? [] : [$command], $said);

        if (null !== $heading) {
            $this->assertStringContainsString($heading, $this->list());
        }
    }

    /**
     * @return iterable<string, array{string|null, string, string|null}>
     */
    public static function provideAnInvitationWhoseLinkWorksAgainIsSaidCases(): iterable
    {
        yield 'withdrawn since' => ['REVOKED', 'open', 'withdrawn or ended since'];
        yield 'deleted with the person since' => [null, 'open', 'withdrawn or ended since'];
        yield 'accepted since' => ['ACCEPTED', 'open', 'Leave it for the person to join again'];
        yield 'pending then and now' => ['open', 'open', null];
        yield 'its link lapsed in the meantime' => ['REVOKED', 'EXPIRED', null];
    }

    #[Test]
    public function anOrganizationCreatedSinceIsSaidByItsName(): void
    {
        $this->access('live', [self::ORGANIZATIONS]);
        $this->access('of-the-dump', ['organization ' . self::FIRST . ' First']);

        $this->assertSame(0, $this->restore([])['exit']);

        $this->assertStringContainsString("created since, which are gone with everything in them:\n    "
            . self::SECOND . '  Second', $this->list());
    }

    #[Test]
    public function theListIsPrivateAndStaysUntilItIsDealtWith(): void
    {
        $result = $this->restoreWithAnErasedAccount();

        $this->assertSame(0, $result['exit'], $result['output']);
        $this->assertStringContainsString('identity:gdpr:erase-subject ' . self::PERSON, $result['output']);
        $this->assertStringContainsString($this->directory . '/backups/undone-S1.txt', $result['output']);
        $this->assertSame('0600', \substr(\sprintf('%o', (int) \fileperms($this->listPath())), -4));
        $this->assertFileDoesNotExist($this->statePath(), 'what it was made from is not needed any more');
    }

    #[Test]
    public function aSecondRestoreOfTheSameStampKeepsWhatTheFirstLeftOwed(): void
    {
        $this->assertSame(0, $this->restoreWithAnErasedAccount()['exit']);
        $this->access('live', [self::ORGANIZATIONS]);
        $this->access('of-the-dump', [self::ORGANIZATIONS, 'account ' . self::OTHER . ' ACTIVE']);

        $this->assertSame(0, $this->restore([])['exit']);

        $this->assertStringContainsString('erase-subject ' . self::PERSON, $this->list());
        $this->assertStringContainsString('erase-subject ' . self::OTHER, $this->list());
    }

    #[Test]
    public function aRestoreThatUndidNothingSaysSoAndLeavesNoFile(): void
    {
        $account = 'account ' . self::PERSON . ' ACTIVE';

        $this->assertSame([], $this->saidOf([$account], [$account]));
        $this->assertFileDoesNotExist($this->statePath());
    }

    #[Test]
    public function everyRunSaysWhatIsUndoneForEveryOrganization(): void
    {
        $said = $this->restore([])['output'];

        $acts = ['invitation', 'suspended', 'ADMIN', 'created since'];

        foreach (['EVERY organization', 'administrators of each', ...$acts] as $owed) {
            $this->assertStringContainsString($owed, $said);
        }
    }

    /**
     * @param list<string> $before rows of the database that is replaced
     * @param list<string> $after  rows of the dump
     *
     * @return list<string> the entries of the list, without its headings
     */
    private function saidOf(array $before, array $after): array
    {
        $this->access('live', [self::ORGANIZATIONS, ...$before]);
        $this->access('of-the-dump', [self::ORGANIZATIONS, ...$after]);
        $result = $this->restore([]);
        $this->assertSame(0, $result['exit'], $result['output']);

        if (!\is_file($this->listPath())) {
            $this->assertStringContainsString('Nobody came back', $result['output']);

            return [];
        }

        \preg_match_all('/^ {4,}(.+)$/m', $this->list(), $entries);

        return $entries[1];
    }
}
