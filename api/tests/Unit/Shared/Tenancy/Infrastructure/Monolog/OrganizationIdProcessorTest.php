<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Shared\Tenancy\Infrastructure\Monolog;

use DateTimeImmutable;
use Erpify\Shared\Tenancy\Infrastructure\Monolog\OrganizationIdProcessor;
use Erpify\Shared\Tenancy\Infrastructure\ScopedTenantContext;
use Monolog\Level;
use Monolog\LogRecord;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
#[CoversClass(OrganizationIdProcessor::class)]
final class OrganizationIdProcessorTest extends TestCase
{
    private const string ORGANIZATION = '019877c2-3b4c-7dae-8f41-3c4d5e6f7a8b';

    #[Test]
    public function aRecordCarriesTheOrganizationOfTheWorkThatWroteItAndNothingElseChanges(): void
    {
        $context = new ScopedTenantContext();
        $context->enter(self::ORGANIZATION);
        $record = $this->record();

        $processed = (new OrganizationIdProcessor($context))($record);

        $this->assertSame(['pid' => 7, 'organization_id' => self::ORGANIZATION], $processed->extra);
        $this->assertSame(['key' => 'value'], $processed->context);
    }

    #[Test]
    public function workThatActsForNoOrganizationLeavesTheKeyOut(): void
    {
        $processed = (new OrganizationIdProcessor(new ScopedTenantContext()))($this->record());

        $this->assertSame(['pid' => 7], $processed->extra);
    }

    private function record(): LogRecord
    {
        return new LogRecord(
            new DateTimeImmutable('2017-03-08T14:22:37+00:00'),
            'app',
            Level::Info,
            'something happened',
            ['key' => 'value'],
            ['pid' => 7],
        );
    }
}
