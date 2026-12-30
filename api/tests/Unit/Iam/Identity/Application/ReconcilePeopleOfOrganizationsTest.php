<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Iam\Identity\Application;

use DateInterval;
use Erpify\Iam\Identity\Application\PersonReferenceProbeFailed;
use Erpify\Iam\Identity\Application\ReconcilePeopleOfOrganizations;
use Erpify\Iam\Identity\Application\StrayPersonReferences;
use Erpify\Iam\Identity\Domain\Entity\ErasureResweep;
use Erpify\Iam\Identity\Domain\Repository\LiveIdentityDirectory;
use Erpify\Shared\Clock\Domain\SystemClock;
use Erpify\Tests\Double\Clock\FixedClock;
use Erpify\Tests\Support\PHPUnit\FreezeSystemClockExtension;
use Erpify\Tests\Unit\Shared\Audit\Infrastructure\Double\FixedPeopleNamedByOrganization;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * @internal
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 */
#[CoversClass(ReconcilePeopleOfOrganizations::class)]
#[CoversClass(StrayPersonReferences::class)]
final class ReconcilePeopleOfOrganizationsTest extends TestCase
{
    private const string FIRST = '0190f400-0000-7000-8000-0000000000d1';

    private const string SECOND = '0190f400-0000-7000-8000-0000000000d2';

    private const string PERSON = '0190f400-0000-7000-8000-0000000000c1';

    /** The trail of both names the person, and only the one that does not have them is at fault. */
    #[Test]
    public function onlyTheOrganizationThatDoesNotHaveThemIsAtFault(): void
    {
        $strays = $this->reconciler([self::FIRST => [self::PERSON], self::SECOND => []], [self::PERSON])->strays();

        $this->assertTrue($strays->found());
        $this->assertSame([self::SECOND], \array_keys($strays->byOrganization));
    }

    /** An id no identity backs is the other control's finding, and its repair is another act. */
    #[Test]
    public function anErasedPersonIsLeftToTheOtherControl(): void
    {
        $strays = $this->reconciler([self::FIRST => []], [])->strays();

        $this->assertFalse($strays->found());
        $this->assertSame(0, $strays->total());
    }

    /** What somebody did there names them as much as what was done to them. */
    #[Test]
    public function whatTheyDidThereIsReadToo(): void
    {
        $strays = $this->reconciler([self::FIRST => []], [self::PERSON], [self::FIRST => [self::PERSON]])->strays();

        $this->assertSame(
            [self::FIRST => ['audit_log.actor_id' => [self::PERSON], 'audit_log.resource_id' => [self::PERSON]]],
            $strays->byOrganization,
        );
    }

    /**
     * Whatever became of them, a member again or an account that is gone: the re-sweep still did not end.
     *
     * @param array<string, list<string>> $overdue
     */
    #[Test]
    #[DataProvider('provideAResweepThatNeverEndedIsToldByItsAgeCases')]
    public function aResweepThatNeverEndedIsToldByItsAge(string $age, array $overdue): void
    {
        SystemClock::set(new FixedClock(SystemClock::now()->sub(new DateInterval($age))));
        $ofOne = ErasureResweep::scheduleForOneWhoLeft(self::PERSON, self::SECOND);
        $ofAll = ErasureResweep::scheduleFor(self::PERSON);
        FreezeSystemClockExtension::pin();

        foreach ([[], [self::PERSON]] as $live) {
            $strays = $this
                ->reconciler([self::FIRST => [self::PERSON]], $live, resweeps: [$ofOne, $ofAll])
                ->strays()
            ;

            $this->assertSame($overdue, $strays->overdue);
            $this->assertSame([] !== $overdue, $strays->found());
            $this->assertSame(\count($overdue), $strays->total());
        }
    }

    /** @return iterable<string, array{string, array<string, list<string>>}> */
    public static function provideAResweepThatNeverEndedIsToldByItsAgeCases(): iterable
    {
        yield 'two windows, and a tick may still be running' => ['PT2H', []];
        yield 'a second more' => ['PT2H1S', [self::SECOND => [self::PERSON]]];
    }

    #[Test]
    public function aReadThatFailsIsNoVerdict(): void
    {
        $identities = $this->createStub(LiveIdentityDirectory::class);
        $identities->method('existingIdsAmong')->willThrowException(new RuntimeException('connection lost'));
        $reconciler = new ReconcilePeopleOfOrganizations(
            new FixedPeopleOfOrganizations([self::FIRST => []]),
            new FixedPeopleNamedByOrganization([self::FIRST => [self::PERSON]]),
            [],
            $identities,
            new InMemoryErasureResweepRepository(),
            new FixedClock(SystemClock::now()),
        );

        $this->expectException(PersonReferenceProbeFailed::class);

        $reconciler->strays();
    }

    /**
     * @param array<string, list<string>> $people
     * @param list<string>                $live
     * @param array<string, list<string>> $actors
     * @param list<ErasureResweep>        $resweeps
     */
    private function reconciler(
        array $people,
        array $live,
        array $actors = [],
        array $resweeps = [],
    ): ReconcilePeopleOfOrganizations {
        return new ReconcilePeopleOfOrganizations(
            new FixedPeopleOfOrganizations($people),
            new FixedPeopleNamedByOrganization(\array_fill_keys(\array_keys($people), [self::PERSON]), $actors),
            [],
            new InMemoryLiveIdentityDirectory($live),
            new InMemoryErasureResweepRepository(...$resweeps),
            new FixedClock(SystemClock::now()),
        );
    }
}
