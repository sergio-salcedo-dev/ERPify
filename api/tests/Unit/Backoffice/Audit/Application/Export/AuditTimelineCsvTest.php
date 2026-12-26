<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Backoffice\Audit\Application\Export;

use Erpify\Backoffice\Audit\Application\Export\AuditTimelineCsv;
use Erpify\Backoffice\Audit\Application\Export\SpreadsheetSafeRecord;
use Erpify\Backoffice\Audit\Application\Resource\AuditTimelineResource;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionProperty;

/**
 * @internal
 */
#[CoversClass(AuditTimelineCsv::class)]
#[CoversClass(SpreadsheetSafeRecord::class)]
final class AuditTimelineCsvTest extends TestCase
{
    #[Test]
    public function theHeaderIsAByteOrderMarkAndTheMachineColumnNames(): void
    {
        $csv = new AuditTimelineCsv();
        $this->assertSame(
            "\u{FEFF}id,occurredOn,level,action,actorType,actorId,correlationId,resourceType,resourceId,"
            . "actorErased,resourceErased\r\n",
            $csv->header(),
        );
    }

    #[Test]
    public function theColumnsAreExactlyTheFieldsTheTimelineShows(): void
    {
        $resource = new ReflectionClass(AuditTimelineResource::class);
        $shown = \array_map(
            static fn (ReflectionProperty $property): string => $property->getName(),
            $resource->getProperties(ReflectionProperty::IS_PUBLIC),
        );

        $this->assertSame(AuditTimelineCsv::COLUMNS, $shown);
    }

    #[Test]
    public function aRowCarriesEveryFieldInColumnOrder(): void
    {
        $csv = new AuditTimelineCsv();
        $this->assertSame(
            '0190a001-0000-7000-8000-000000000001,2026-03-01T12:00:00.123456+00:00,change,BANK_UPDATED,user,'
            . '11111111-1111-7111-8111-111111111111,0190c000-0000-7000-8000-000000000000,Bank,'
            . "22222222-2222-7222-8222-222222222222,true,false\r\n",
            $csv->row(AuditTimelineEntryMother::complete()),
        );
    }

    #[Test]
    public function anAbsentValueIsAnEmptyCellAndTheInstantKeepsItsOffset(): void
    {
        $csv = new AuditTimelineCsv();
        $this->assertSame(
            '0190a001-0000-7000-8000-000000000001,2026-03-01T12:00:00.123456+02:00,security,LOGIN,anonymous,,,,,'
            . "false,false\r\n",
            $csv->row(AuditTimelineEntryMother::withAction('LOGIN')),
        );
    }

    #[Test]
    #[DataProvider('provideACellIsQuotedAndNeutralisedCases')]
    public function aCellIsQuotedAndNeutralised(string $cell, string $expected): void
    {
        $this->assertSame($expected . "\r\n", SpreadsheetSafeRecord::of([$cell]));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function provideACellIsQuotedAndNeutralisedCases(): iterable
    {
        yield 'plain text' => ['BANK_UPDATED', 'BANK_UPDATED'];
        yield 'a comma' => ['a,b', '"a,b"'];
        yield 'a double quote' => ['a"b', '"a""b"'];
        yield 'a line break' => ["a\r\nb", "\"a\r\nb\""];
        yield 'an equals sign' => ['=1+1', "'=1+1"];
        yield 'a plus sign' => ['+1', "'+1"];
        yield 'a minus sign' => ['-1', "'-1"];
        yield 'an at sign' => ['@SUM(A1)', "'@SUM(A1)"];
        yield 'a full-width equals sign' => ['＝1+1', "'＝1+1"];
        yield 'a trigger after spaces' => ['  =1', "  '=1"];
        yield 'a trigger after a non-breaking space' => ["\u{00A0}=1", "\u{00A0}'=1"];
        yield 'a trigger after a byte order mark' => ["\u{FEFF}=1", "\u{FEFF}'=1"];
        yield 'a trigger after a tab' => ["\t=1", "\"\t'=1\""];
        yield 'a trigger after a line break' => ["a\n=1", "\"a\n'=1\""];
        yield 'a trigger a semicolon-splitting reader would isolate' => ['a;=1', "\"a;'=1\""];
        yield 'a trigger behind a quote such a reader would strip' => ['a;"=1', "\"a;\"\"'=1\""];
        yield 'an operator inside a word' => ['a=1', 'a=1'];
        yield 'a hyphen inside an identifier' => ['0190a001-0000', '0190a001-0000'];
        yield 'bytes that are not UTF-8' => ["\xFF=1", "'\xFF=1"];
    }
}
