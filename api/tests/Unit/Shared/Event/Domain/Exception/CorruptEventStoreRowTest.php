<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Shared\Event\Domain\Exception;

use Erpify\Shared\Event\Domain\Exception\CorruptEventStoreRow;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Throwable;
use ValueError;

/**
 * @internal
 */
#[CoversClass(CorruptEventStoreRow::class)]
final class CorruptEventStoreRowTest extends TestCase
{
    public function testARowThatCannotBeReadIsNamedAndNothingItHoldsIs(): void
    {
        $why = CorruptEventStoreRow::malformedPayloadMember('an.event', 'name', 'a string');
        $malformed = CorruptEventStoreRow::unreadable('an.event', 2, 42, $why);
        $unknown = CorruptEventStoreRow::unreadable('an.event', 2, 42, new ValueError('"a person" is not a role'));

        $this->assertSame(
            'The stored "an.event" (v2) of row 42 cannot be read: The stored "an.event" payload member "name" is not '
            . 'a string.',
            $malformed->getMessage(),
        );
        $this->assertSame($why, $malformed->getPrevious());
        $this->assertSame('The stored "an.event" (v2) of row 42 cannot be read: ValueError', $unknown->getMessage());
        $this->assertNotInstanceOf(Throwable::class, $unknown->getPrevious());
        $this->assertSame(
            ['event_name' => 'an.event', 'event_version' => 2, 'sequence' => 42],
            $unknown->context(),
        );
    }

    public function testCarriesTheOffendingColumn(): void
    {
        $exception = CorruptEventStoreRow::nonNumericColumn('sequence');

        $this->assertSame('corrupt-event-store-row', $exception->type());
        $this->assertSame(['column' => 'sequence'], $exception->context());
    }

    public function testNonObjectColumnCarriesTheOffendingColumn(): void
    {
        $exception = CorruptEventStoreRow::nonObjectColumn('payload', 42);

        $this->assertSame('corrupt-event-store-row', $exception->type());
        $this->assertSame(['column' => 'payload', 'sequence' => 42], $exception->context());
    }

    public function testARowThatNamesNoOrganizationSaysWhichItIs(): void
    {
        $exception = CorruptEventStoreRow::withoutOrganization('erpify.backoffice.bank.created', 42);

        $this->assertSame('corrupt-event-store-row', $exception->type());
        $this->assertStringContainsString('row 42', $exception->getMessage());
        $this->assertSame(
            ['event_name' => 'erpify.backoffice.bank.created', 'sequence' => 42],
            $exception->context(),
        );
    }
}
