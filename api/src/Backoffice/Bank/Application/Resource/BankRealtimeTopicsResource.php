<?php

declare(strict_types=1);

namespace Erpify\Backoffice\Bank\Application\Resource;

/**
 * Wire contract of the topics a client may subscribe to for its organization's banks. In `detail`, the client puts
 * the bank's id in the place of `{id}`.
 */
final readonly class BankRealtimeTopicsResource
{
    public function __construct(public string $collection, public string $detail)
    {
    }
}
