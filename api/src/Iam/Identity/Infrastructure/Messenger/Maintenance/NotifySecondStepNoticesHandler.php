<?php

declare(strict_types=1);

namespace Erpify\Iam\Identity\Infrastructure\Messenger\Maintenance;

use Erpify\Iam\Identity\Application\NotifySecondStepNotices;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Runs the second-step notice sweep on each scheduled tick. A pure edge: the sweep owns the policy and the clock.
 */
#[AsMessageHandler]
final readonly class NotifySecondStepNoticesHandler
{
    public function __construct(private NotifySecondStepNotices $notifier)
    {
    }

    public function __invoke(NotifySecondStepNoticesMessage $message): void
    {
        unset($message);

        $this->notifier->notifyOwners();
    }
}
