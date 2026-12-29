<?php

declare(strict_types=1);

namespace Erpify\Backoffice\Bank\Infrastructure\Realtime;

use Erpify\Backoffice\Bank\Domain\MercureBankTopic;
use Erpify\Backoffice\Bank\Infrastructure\Security\BankPermission;
use Erpify\Shared\Realtime\Domain\RealtimeTopic;
use Erpify\Shared\Realtime\Infrastructure\RealtimeFeed;
use Override;

final readonly class BankRealtimeFeed implements RealtimeFeed
{
    #[Override]
    public function permission(): string
    {
        return BankPermission::READ;
    }

    /**
     * @return non-empty-array<string, RealtimeTopic>
     */
    #[Override]
    public function topics(): array
    {
        return ['collection' => MercureBankTopic::collection(), 'detail' => MercureBankTopic::detail()];
    }
}
