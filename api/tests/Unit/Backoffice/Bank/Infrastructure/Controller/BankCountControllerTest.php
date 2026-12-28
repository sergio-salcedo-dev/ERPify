<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Backoffice\Bank\Infrastructure\Controller;

use Erpify\Backoffice\Bank\Application\BankCounter;
use Erpify\Backoffice\Bank\Application\Projection\BankCountReadModel;
use Erpify\Backoffice\Bank\Infrastructure\Controller\BankCountController;
use Erpify\Tests\Double\Tenancy\FixedTenantContext;
use Erpify\Tests\Support\ResourceResponderBuilder;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Response;

/**
 * @internal
 */
#[CoversClass(BankCounter::class)]
#[CoversClass(BankCountController::class)]
final class BankCountControllerTest extends TestCase
{
    #[Test]
    public function itReturnsTheProjectedTotalAsJson(): void
    {
        $readModel = $this->createMock(BankCountReadModel::class);
        $readModel->expects($this->once())->method('total')
            ->with(FixedTenantContext::ORGANIZATION_ID)
            ->willReturn(7)
        ;
        $counter = new BankCounter($readModel, new FixedTenantContext());

        $response = (new BankCountController($counter, ResourceResponderBuilder::bare()))();

        $this->assertSame(Response::HTTP_OK, $response->getStatusCode(), (string) $response->getContent());
        $this->assertSame('{"total":7}', $response->getContent());
    }
}
