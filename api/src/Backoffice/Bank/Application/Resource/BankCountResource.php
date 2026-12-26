<?php

declare(strict_types=1);

namespace Erpify\Backoffice\Bank\Application\Resource;

/**
 * Wire contract of the bank total (`GET /banks/count`). It is answered bare, with no `data` envelope.
 */
final readonly class BankCountResource
{
    public function __construct(public int $total)
    {
    }
}
