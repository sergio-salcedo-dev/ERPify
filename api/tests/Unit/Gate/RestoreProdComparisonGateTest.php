<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Gate;

use Erpify\Tests\Support\ProdBackupScriptTestCase;
use Erpify\Tests\Support\RestoresOverALiveDatabase;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;

/**
 * What `scripts/deploy/restore-prod.sh` says differs between the database it replaced and the restored one. That the
 * real statement answers in this shape is RestoreOverNewerSchemaGateTest's; when it cannot be asked,
 * RestoreProdLiveStateGateTest's.
 *
 * **What a green does not prove.** That the procedure of the runbook the list sends to repeats each act.
 *
 * @internal
 *
 * @SuppressWarnings("PHPMD.TooManyPublicMethods") one method per kind of fact, and per way of saying it
 */
#[CoversNothing]
final class RestoreProdComparisonGateTest extends ProdBackupScriptTestCase
{
    use RestoresOverALiveDatabase;

    private const string INVITATION = '019b0000-0000-7000-8000-0000000000e1';

    private const string IN_THE_FIRST = ' in ' . self::FIRST . ' (First): ';

    /**
     * @param list<string> $before
     * @param list<string> $after
     * @param list<string> $said
     */
    #[Test]
    #[DataProvider('provideWhatDiffersIsSaidWithBothValuesCases')]
    public function whatDiffersIsSaidWithBothValues(array $before, array $after, string $heading, array $said): void
    {
        $this->assertSame($said, $this->saidOf($before, $after));
        $this->assertStringContainsString($heading, $this->list());
    }

    /**
     * @return iterable<string, array{list<string>, list<string>, string, list<string>}>
     */
    public static function provideWhatDiffersIsSaidWithBothValuesCases(): iterable
    {
        $account = 'account ' . self::PERSON . ' - ';
        $membership = 'membership ' . self::PERSON . ' ' . self::FIRST . ' ';
        $member = 'membership ' . self::PERSON . self::IN_THE_FIRST;
        $back = 'erased or removed since, or lost there, or created after it if that';
        $gone = 'In the replaced database and not in the backup, so gone now';
        $both = 'In both, and different (replaced database -> now)';

        yield 'an account and its membership' => [
            [],
            [$account . 'ACTIVE', $membership . 'ACTIVE,_ADMIN'],
            $back,
            ['account ' . self::PERSON . ': ACTIVE', $member . 'ACTIVE, ADMIN'],
        ];
        yield 'an account and a membership the backup has not' => [
            [$account . 'ACTIVE', $membership . 'ACTIVE,_VIEWER'],
            [],
            $gone,
            ['account ' . self::PERSON . ': ACTIVE', $member . 'ACTIVE, VIEWER'],
        ];
        yield 'suspended' => [
            [$membership . 'SUSPENDED,_VIEWER'],
            [$membership . 'ACTIVE,_VIEWER'],
            $both,
            [$member . 'SUSPENDED, VIEWER -> ACTIVE, VIEWER'],
        ];
        yield 'made an administrator' => [
            [$membership . 'ACTIVE,_ADMIN'],
            [$membership . 'ACTIVE,_VIEWER'],
            $both,
            [$member . 'ACTIVE, ADMIN -> ACTIVE, VIEWER'],
        ];
        yield 'an account in another state' => [
            [$account . 'INVITED'],
            [$account . 'ACTIVE'],
            $both,
            ['account ' . self::PERSON . ': INVITED -> ACTIVE'],
        ];
        yield 'an account of a database that kept no status, beside a difference' => [
            [$account, $membership . 'SUSPENDED,_VIEWER'],
            [$account . 'ACTIVE', $membership . 'ACTIVE,_VIEWER'],
            $both,
            [$member . 'SUSPENDED, VIEWER -> ACTIVE, VIEWER'],
        ];
        yield 'an organization the backup has not' => [
            ['organization ' . self::OTHER . ' - Third'],
            [],
            $gone,
            ['organization ' . self::OTHER . ': Third'],
        ];
        yield 'an organization with another name' => [
            ['organization ' . self::OTHER . ' - Third'],
            ['organization ' . self::OTHER . ' - Fourth'],
            $both,
            ['organization ' . self::OTHER . ': Third -> Fourth'],
        ];
    }

    /**
     * @param list<string> $members
     */
    #[Test]
    #[DataProvider('provideAnInvitationWhoseLinkChangesIsSaidCases')]
    public function anInvitationWhoseLinkChangesIsSaid(
        array $members,
        ?string $before,
        ?string $after,
        ?string $said,
    ): void {
        $invitation = 'invitation ' . self::INVITATION . ' ' . self::FIRST . ' ';

        $entries = $this->saidOf(
            [...$members, ...(null === $before ? [] : [$invitation . $before])],
            [...$members, ...(null === $after ? [] : [$invitation . $after])],
        );

        $this->assertSame(
            null === $said ? [] : ['invitation ' . self::INVITATION . self::IN_THE_FIRST . $said],
            $entries,
        );
    }

    /**
     * @return iterable<string, array{list<string>, string|null, string|null, string|null}>
     */
    public static function provideAnInvitationWhoseLinkChangesIsSaidCases(): iterable
    {
        $accepted = 'ACCEPTED ' . self::PERSON;
        $by = 'ACCEPTED by ' . self::PERSON . ', membership ';
        $suspended = ['membership ' . self::PERSON . ' ' . self::FIRST . ' SUSPENDED,_VIEWER'];

        yield 'withdrawn' => [[], 'REVOKED', 'open_until_J', 'REVOKED -> open until J'];
        yield 'deleted with the person' => [[], null, 'open_until_J', 'absent -> open until J'];
        yield 'accepted by somebody suspended since' => [
            $suspended,
            $accepted,
            'open_until_J',
            $by . 'SUSPENDED, VIEWER -> open until J',
        ];
        yield 'accepted by somebody who is in it no more' => [
            [],
            $accepted,
            'open_until_J',
            $by . 'absent -> open until J',
        ];
        yield 'sent again' => [[], 'open_until_K', 'open_until_J', 'open until K -> open until J'];
        yield 'sent since' => [[], 'open_until_J', null, 'open until J -> absent'];
        yield 'pending in both' => [[], 'open_until_J', 'open_until_J', null];
        yield 'its link lapsed in the meantime' => [[], 'REVOKED', 'EXPIRED', null];
    }

    /**
     * Neither act leaves a difference in who may enter, and whoever had taken the account is in it again: the password
     * and the factor of the backup are theirs. What was done is known here, so the command is given.
     *
     * @param list<string> $before
     * @param list<string> $after
     * @param list<string> $said
     */
    #[Test]
    #[DataProvider('provideAnAccountSecuredSinceIsSomebodyWhoIsBackCases')]
    public function anAccountSecuredSinceIsSomebodyWhoIsBack(array $before, array $after, array $said): void
    {
        $account = 'account ' . self::PERSON . ' - ACTIVE';

        $this->assertSame($said, $this->saidOf([$account, ...$before], [$account, ...$after]));

        if ([] !== $said) {
            $this->assertNotContains('start php messenger_worker scheduler_worker', $this->calls());
        }
    }

    /**
     * @return iterable<string, array{list<string>, list<string>, list<string>}>
     */
    public static function provideAnAccountSecuredSinceIsSomebodyWhoIsBackCases(): iterable
    {
        $secured = 'secured ' . self::PERSON . ' - ';
        $reset = 'factor-reset ' . self::PERSON . ' - ';
        $said = 'account ' . self::PERSON . ': ';
        $secure = $said . 'secured on D2 UTC. Repeat identity:account:secure ' . self::PERSON . ' --force';

        yield 'since the backup' => [[$secured . 'D2'], [], [$secure]];
        yield 'again since the backup' => [[$secured . 'D2'], [$secured . 'D1'], [$secure]];
        yield 'before the backup' => [[$secured . 'D1'], [$secured . 'D1'], []];
        yield 'the trail of the replaced database no longer has it' => [[], [$secured . 'D1'], []];
        yield 'the older one is the replaced database' => [[$secured . 'D1'], [$secured . 'D2'], []];
        yield 'its second factor reset since' => [
            [$reset . 'D2'],
            [],
            [$said . 'second factor reset on D2 UTC. Repeat identity:second-factor:reset <its address> --force'],
        ];
    }

    #[Test]
    public function anAccountSecuredSinceThatTheBackupHasNotIsOnlyGone(): void
    {
        $this->assertSame(
            ['account ' . self::PERSON . ': ACTIVE'],
            $this->saidOf(['account ' . self::PERSON . ' - ACTIVE', 'secured ' . self::PERSON . ' - D2'], []),
        );
    }

    /** Two databases do not say why they differ, so nothing here may be run on their word. */
    #[Test]
    public function theListHasNoCommandAndSendsToTheProcedure(): void
    {
        $this->assertSame(0, $this->restoreWithAnErasedAccount()['exit']);

        $this->assertDoesNotMatchRegularExpression(
            '/erase-subject|membership:|invitation:revoke|console|--organization/',
            $this->list(),
        );

        $this->assertStringContainsString('docs/vps-deployment.md § After a restore', $this->list());

        foreach (['passwords', 'second factors', 'sessions', 'audit:gdpr:erase', 'avatars'] as $unseen) {
            $this->assertStringContainsString($unseen, $this->list(), 'what the list cannot see is named in it');
        }
        $this->assertContains('#### After a restore', (array) \file(
            __DIR__ . '/../../../../docs/vps-deployment.md',
            FILE_IGNORE_NEW_LINES,
        ));
    }

    #[Test]
    #[DataProvider('provideTheListSaysFirstThatTheBackupIsTheNewerOneCases')]
    public function theListSaysFirstThatTheBackupIsTheNewerOne(string $live, string $backup, ?string $said): void
    {
        $this->access('live', [self::ORGANIZATIONS], $live);
        $this->access('of-the-dump', [self::ORGANIZATIONS, 'account ' . self::PERSON . ' - ACTIVE'], $backup);

        $this->assertSame(0, $this->restore([])['exit']);

        $second = \explode("\n", $this->list())[1] ?? '';

        if (null === $said) {
            $this->assertStringNotContainsString('erase nobody', $this->list());

            return;
        }

        $this->assertStringContainsString($said, $second);
        $this->assertStringContainsString('erase nobody on the strength of it', $this->list());
    }

    /**
     * @return iterable<string, array{string, string, string|null}>
     */
    public static function provideTheListSaysFirstThatTheBackupIsTheNewerOneCases(): iterable
    {
        yield 'newer' => ['2026-12-01', '2026-12-02', 'THIS RESTORE GOES FORWARD'];
        yield 'older' => ['2026-12-02', '2026-12-01', null];
        yield 'taken just now' => ['2026-12-01', '2026-12-01', null];
    }

    #[Test]
    public function aBackupOfUnknownAgeIsNotTakenForAnOlderOne(): void
    {
        $this->access('live', [self::ORGANIZATIONS]);
        \file_put_contents(
            $this->directory . '/access/of-the-dump',
            \strtr(self::ORGANIZATIONS . "\naccount " . self::PERSON . ' - ACTIVE', [' ' => "\t"]) . "\nend\n",
        );

        $this->assertSame(0, $this->restore([])['exit']);

        $this->assertStringContainsString('erase nobody on the strength of it', $this->list());
    }

    #[Test]
    public function theListIsPrivateAndStaysUntilItIsDealtWith(): void
    {
        $result = $this->restoreWithAnErasedAccount();

        $this->assertSame(0, $result['exit'], $result['output']);
        $this->assertStringContainsString('account ' . self::PERSON, $result['output']);
        $this->assertStringContainsString($this->listPath(), $result['output']);
        $this->assertSame('0600', \substr(\sprintf('%o', (int) \fileperms($this->listPath())), -4));
        $this->assertFileDoesNotExist($this->statePath(), 'what it was made from is not needed any more');
    }

    #[Test]
    public function aSecondRestoreOfTheSameStampAddsItsOwnBlockAndPrintsThatOne(): void
    {
        $this->assertSame(0, $this->restoreWithAnErasedAccount()['exit']);
        $this->access('live', [self::ORGANIZATIONS]);
        $this->access('of-the-dump', [self::ORGANIZATIONS, 'account ' . self::OTHER . ' - ACTIVE']);

        $result = $this->restore([]);

        $this->assertSame(0, $result['exit']);
        $this->assertStringContainsString('account ' . self::PERSON, $this->list());
        $this->assertStringContainsString('account ' . self::OTHER, $this->list());
        $this->assertSame(2, \substr_count($this->list(), '== Restore of S1, run on '));
        $this->assertStringNotContainsString(self::PERSON, $result['output']);
        $this->assertStringContainsString('still owed', $result['output']);
    }

    #[Test]
    public function aRestoreThatUndidNothingSaysSoAndLeavesNoFile(): void
    {
        $account = 'account ' . self::PERSON . ' - ACTIVE';

        $this->assertSame([], $this->saidOf([$account], [$account]));
        $this->assertFileDoesNotExist($this->statePath());
    }

    /** The same dump twice: the second finds itself live, and the first one's list is not dealt with. */
    #[Test]
    public function nobodyCameBackIsNotSaidWhileAnEarlierListIsStillThere(): void
    {
        $this->assertSame(0, $this->restoreWithAnErasedAccount()['exit']);

        $result = $this->restore([]);

        $this->assertSame(0, $result['exit']);
        $this->assertStringNotContainsString('Nobody came back', $result['output']);
        $this->assertStringContainsString('still owed', $result['output']);
        $this->assertStringContainsString('says nothing of the restores before it', $result['output']);
        $this->assertStringContainsString($this->listPath(), $result['output']);
    }

    #[Test]
    public function aListThatCannotBeWrittenIsStillPrinted(): void
    {
        \mkdir($this->listPath());

        $result = $this->restoreWithAnErasedAccount();

        $this->assertSame(0, $result['exit'], $result['output']);
        $this->assertStringContainsString('account ' . self::PERSON . ': ACTIVE', $result['output']);
        $this->assertStringContainsString('copy it from here', $result['output']);
        $this->assertNotContains('start php messenger_worker scheduler_worker', $this->calls());
        \rmdir($this->listPath());
    }

    #[Test]
    public function writersThatDoNotStartDoNotHideTheReminder(): void
    {
        $result = $this->restore(['FAKE_START_EXIT' => '1']);

        $this->assertNotSame(0, $result['exit']);
        $this->assertStringContainsString('identity:gdpr:erase-subject', $result['output']);
    }

    /** Above all when there is no list. */
    #[Test]
    public function everyRunSaysWhatIsUndoneAndWhatTheLogRepeats(): void
    {
        $this->unreadable('live');
        $said = $this->restore(['LIVE_STATE_OVERRIDE' => 'live_unreadable'])['output'];

        $acts = ['invitation works again', 'suspended', 'ADMIN', 'created since', 'administrators of each'];
        $commands = [
            'iam:invitation:revoke',
            'identity:membership:demote',
            'identity:membership:remove',
            'bank-account:gdpr:erase-subject',
            'identity:gdpr:erase-subject',
            'audit:gdpr:erase',
            'identity:account:secure',
            'identity:second-factor:reset',
        ];

        foreach (['EVERY organization', ...$acts, ...$commands] as $owed) {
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

        \preg_match_all('/^ {4}(\S.+)$/m', $this->list(), $entries);

        return $entries[1];
    }
}
