<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Backoffice\Audit\Infrastructure\Persistence\Dbal;

use Erpify\Backoffice\Audit\Infrastructure\Persistence\Dbal\AuditActions;
use Erpify\Backoffice\Audit\Infrastructure\Persistence\Dbal\RememberedAuditActions;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
#[CoversClass(RememberedAuditActions::class)]
final class RememberedAuditActionsTest extends TestCase
{
    #[Test]
    public function eachQuestionIsAskedOnceAnEmptyAnswerIncluded(): void
    {
        $actions = $this->createMock(AuditActions::class);
        $actions->expects($this->exactly(3))->method('containing')->willReturnMap([
            ['one', 'login', ['LOGIN']],
            ['two', 'login', []],
            ['one', 'route', ['ROUTE']],
        ]);
        $remembered = new RememberedAuditActions($actions);

        for ($round = 0; $round < 2; ++$round) {
            $this->assertSame(['LOGIN'], $remembered->containing('one', 'login'));
            $this->assertSame([], $remembered->containing('two', 'login'));
            $this->assertSame(['ROUTE'], $remembered->containing('one', 'route'));
        }
    }
}
