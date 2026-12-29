<?php

declare(strict_types=1);

namespace Erpify\Backoffice\BankAccount\Application\Resource;

/**
 * Wire contract of the topics a client may subscribe to for its organization's bank accounts. The client puts the
 * bank's id in the place of `{bankId}` in `bankCollection`, and the account's in the place of `{id}` in `detail`.
 */
final readonly class BankAccountRealtimeTopicsResource
{
    public function __construct(
        public string $collection,
        public string $bankCollection,
        public string $detail,
    ) {
    }
}
