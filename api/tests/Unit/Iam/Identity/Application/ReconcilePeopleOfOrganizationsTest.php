<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Iam\Identity\Application;

use Erpify\Iam\Identity\Application\PersonReferenceProbeFailed;
use Erpify\Iam\Identity\Application\ReconcilePeopleOfOrganizations;
use Erpify\Iam\Identity\Application\StrayPersonReferences;
use Erpify\Iam\Identity\Domain\Repository\LiveIdentityDirectory;
use Erpify\Tests\Unit\Shared\Audit\Infrastructure\Double\FixedPersonResourceReferences;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * @internal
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

    #[Test]
    public function aReadThatFailsIsNoVerdict(): void
    {
        $identities = $this->createStub(LiveIdentityDirectory::class);
        $identities->method('existingIdsAmong')->willThrowException(new RuntimeException('connection lost'));
        $reconciler = new ReconcilePeopleOfOrganizations(
            new FixedPeopleOfOrganizations([self::FIRST => []]),
            new FixedPersonResourceReferences([self::PERSON]),
            [],
            $identities,
        );

        $this->expectException(PersonReferenceProbeFailed::class);

        $reconciler->strays();
    }

    /**
     * @param array<string, list<string>> $people
     * @param list<string>                $live
     */
    private function reconciler(array $people, array $live): ReconcilePeopleOfOrganizations
    {
        return new ReconcilePeopleOfOrganizations(
            new FixedPeopleOfOrganizations($people),
            new FixedPersonResourceReferences([self::PERSON]),
            [],
            new InMemoryLiveIdentityDirectory($live),
        );
    }
}
