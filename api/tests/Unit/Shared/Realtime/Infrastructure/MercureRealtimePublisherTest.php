<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Shared\Realtime\Infrastructure;

use Erpify\Shared\Realtime\Domain\RealtimeTopic;
use Erpify\Shared\Realtime\Infrastructure\MercureRealtimePublisher;
use Erpify\Tests\Behat\Support\Mercure\RecordingHub;
use Erpify\Tests\Double\Tenancy\FixedTenantContext;
use LogicException;
use Override;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
#[CoversClass(MercureRealtimePublisher::class)]
final class MercureRealtimePublisherTest extends TestCase
{
    #[Override]
    protected function setUp(): void
    {
        RecordingHub::reset();
    }

    protected function tearDown(): void
    {
        RecordingHub::reset();
    }

    #[Test]
    public function everyTopicIsOfTheOneOrganizationAndTheUpdateIsPrivate(): void
    {
        (new MercureRealtimePublisher(new RecordingHub()))->publish(
            FixedTenantContext::ORGANIZATION_ID,
            [RealtimeTopic::named('test:all'), RealtimeTopic::named('test:others')],
            ['type' => 'x'],
        );

        $updates = RecordingHub::updates();
        $this->assertCount(1, $updates);
        $prefix = 'urn:erpify:org:' . FixedTenantContext::ORGANIZATION_ID;
        $this->assertSame([$prefix . ':test:all', $prefix . ':test:others'], $updates[0]->getTopics());
        $this->assertTrue($updates[0]->isPrivate());
        $this->assertSame('{"type":"x"}', $updates[0]->getData());
    }

    #[Test]
    public function aTemplateIsNotPublishedOn(): void
    {
        try {
            (new MercureRealtimePublisher(new RecordingHub()))->publish(
                FixedTenantContext::ORGANIZATION_ID,
                [RealtimeTopic::named('test:one:{id}')],
                [],
            );
            $this->fail('A template was published on.');
        } catch (LogicException) {
            $this->assertSame([], RecordingHub::updates());
        }
    }
}
