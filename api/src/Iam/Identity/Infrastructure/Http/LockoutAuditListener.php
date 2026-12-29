<?php

declare(strict_types=1);

namespace Erpify\Iam\Identity\Infrastructure\Http;

use Erpify\Iam\Identity\Application\RecordLockoutAuditBestEffort;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpKernel\Event\TerminateEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Projects a lockout a failed sign-in has just tripped onto the `security` trail, after the response is sent.
 *
 * Only an address that belongs to somebody can trip one, and the row costs a transaction, a locked read, the lookup of
 * the person's organization and an INSERT. On the wire that is time an unknown address never takes, so it is spent once
 * the uniform 401 has left. The failure handler passes the identity as a request attribute and the request is pushed
 * back for the write, both for the reasons {@see RecoveryThrottleAuditListener} gives.
 */
final readonly class LockoutAuditListener
{
    /** Set by the sign-in's failure handler to the id of the identity this attempt locked. */
    public const string LOCKED_IDENTITY_ATTRIBUTE = '_lockout_audit_locked_identity';

    public function __construct(
        private RecordLockoutAuditBestEffort $recordLockoutAudit,
        private RequestStack $requestStack,
    ) {
    }

    #[AsEventListener(event: KernelEvents::TERMINATE)]
    public function onTerminate(TerminateEvent $event): void
    {
        $request = $event->getRequest();
        $userId = $request->attributes->get(self::LOCKED_IDENTITY_ATTRIBUTE);

        if (!\is_string($userId)) {
            return;
        }

        $this->requestStack->push($request);

        try {
            $this->recordLockoutAudit->record($userId);
        } finally {
            $this->requestStack->pop();
        }
    }
}
