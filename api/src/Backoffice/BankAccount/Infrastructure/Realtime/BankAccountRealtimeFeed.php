<?php

declare(strict_types=1);

namespace Erpify\Backoffice\BankAccount\Infrastructure\Realtime;

use Erpify\Backoffice\BankAccount\Domain\MercureBankAccountTopic;
use Erpify\Backoffice\BankAccount\Infrastructure\Security\BankAccountPermission;
use Erpify\Shared\Realtime\Domain\RealtimeTopic;
use Erpify\Shared\Realtime\Infrastructure\RealtimeFeed;
use Override;

final readonly class BankAccountRealtimeFeed implements RealtimeFeed
{
    #[Override]
    public function permission(): string
    {
        return BankAccountPermission::READ;
    }

    /**
     * @return non-empty-array<string, RealtimeTopic>
     */
    #[Override]
    public function topics(): array
    {
        return [
            'collection' => MercureBankAccountTopic::collection(),
            'bankCollection' => MercureBankAccountTopic::bankCollection(),
            'detail' => MercureBankAccountTopic::detail(),
        ];
    }
}
