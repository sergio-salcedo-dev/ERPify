<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Shared\Realtime\Domain;

use Erpify\Shared\Realtime\Domain\RealtimeTopic;
use Erpify\Shared\Uuid\Domain\InvalidUuidException;
use LogicException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
#[CoversClass(RealtimeTopic::class)]
final class RealtimeTopicTest extends TestCase
{
    private const string ORGANIZATION = '0190aaaa-0000-7000-8000-00000000000a';

    private const string RECORD = '0190cccc-0000-7000-8000-00000000000c';

    #[Test]
    public function itsAddressCarriesTheOrganization(): void
    {
        $this->assertSame(
            'urn:erpify:org:0190aaaa-0000-7000-8000-00000000000a:backoffice:banks',
            RealtimeTopic::named('backoffice:banks')->inOrganization(self::ORGANIZATION),
        );
    }

    #[Test]
    public function idsAreWrittenInTheCaseTheHubCompares(): void
    {
        $topic = RealtimeTopic::named('backoffice:bank:{bankId}:accounts')->of(\strtoupper(self::RECORD));

        $this->assertSame(
            'urn:erpify:org:0190aaaa-0000-7000-8000-00000000000a:backoffice:bank:' . self::RECORD . ':accounts',
            $topic->inOrganization(\strtoupper(self::ORGANIZATION)),
        );
    }

    #[Test]
    public function oneThatStillTakesAnIdIsATemplate(): void
    {
        $template = RealtimeTopic::named('backoffice:bank:{id}');

        $this->assertTrue($template->isTemplate());
        $this->assertFalse($template->of(self::RECORD)->isTemplate());
        $this->assertFalse(RealtimeTopic::named('backoffice:banks')->isTemplate());
    }

    #[Test]
    #[DataProvider('provideANameThatCouldWidenItIsRefusedCases')]
    public function aNameThatCouldWidenItIsRefused(string $name): void
    {
        $this->expectException(LogicException::class);
        RealtimeTopic::named($name);
    }

    /** @return iterable<string, array{string}> */
    public static function provideANameThatCouldWidenItIsRefusedCases(): iterable
    {
        yield 'everything' => ['*'];

        yield 'a reserved expansion' => ['backoffice:{+any}'];

        yield 'a whole address' => ['https://erpify.test/banks'];

        yield 'one segment' => ['banks'];

        yield 'an empty segment' => ['backoffice::banks'];

        yield 'a line after it' => ["backoffice:banks\n"];
    }

    #[Test]
    #[DataProvider('notIds')]
    public function anOrganizationThatIsNoIdIsRefused(string $organizationId): void
    {
        $this->expectException(InvalidUuidException::class);
        RealtimeTopic::named('backoffice:banks')->inOrganization($organizationId);
    }

    #[Test]
    #[DataProvider('notIds')]
    public function aRecordThatIsNoIdIsRefused(string $id): void
    {
        $this->expectException(InvalidUuidException::class);
        RealtimeTopic::named('backoffice:bank:{id}')->of($id);
    }

    /** @return iterable<string, array{string}> */
    public static function notIds(): iterable
    {
        yield 'nothing' => [''];

        yield 'everything' => ['*'];

        yield 'a template' => ['{organization}'];
    }

    #[Test]
    #[DataProvider('provideATopicThatDoesNotTakeOneIdRefusesItCases')]
    public function aTopicThatDoesNotTakeOneIdRefusesIt(string $name): void
    {
        $this->expectException(LogicException::class);
        RealtimeTopic::named($name)->of(self::RECORD);
    }

    /** @return iterable<string, array{string}> */
    public static function provideATopicThatDoesNotTakeOneIdRefusesItCases(): iterable
    {
        yield 'none' => ['backoffice:banks'];

        yield 'two' => ['backoffice:bank:{bankId}:account:{id}'];
    }
}
