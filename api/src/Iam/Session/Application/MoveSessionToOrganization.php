<?php

declare(strict_types=1);

namespace Erpify\Iam\Session\Application;

use Erpify\Iam\Session\Domain\Entity\Session;
use Erpify\Iam\Session\Domain\Repository\SessionRepository;
use Erpify\Iam\Session\Domain\SessionId;
use Erpify\Iam\Session\Domain\SubjectAdmission;
use Erpify\Shared\Event\Domain\EventBus;
use Erpify\Shared\Persistence\Application\TransactionManager;

/**
 * Ends the current session and opens another for the same person in another of their organizations, as one act.
 *
 * A session never changes organization, so what moves is the browser: from a row that is retired to a new one. **The
 * new one ends when the old one would have.** Moving proves nothing about who is asking, so it may not prolong a
 * sign-in.
 *
 * The person is held first, as a sign-in holds them ({@see SessionSubjectLock::holdForAdmission()}), and whoever
 * suspends or removes a member holds them too: a move that arrives second finds the suspension, and one that commits
 * first leaves a session that the next request reads the membership for. Then the current session is read again under
 * its own lock, so one that was revoked meanwhile opens nothing.
 *
 * The caller has resolved the organization among the person's own memberships. A request of the retired session that
 * was already admitted goes on, and ends in the organization it was admitted in.
 */
final readonly class MoveSessionToOrganization
{
    public function __construct(
        private SessionRepository $sessions,
        private CurrentSessionReference $currentSession,
        private EventBus $eventBus,
        private TransactionManager $transactionManager,
        private SessionSubjectLock $subjectLock,
    ) {
    }

    /**
     * @return bool whether it moved: `false`, and nothing written, when the session is over or the person may no longer
     *              work in that organization
     */
    public function move(SessionId $current, string $userId, string $organizationId): bool
    {
        $nextId = SessionId::generate();

        $moved = $this->transactionManager->transactional(
            function () use ($current, $userId, $organizationId, $nextId): bool {
                $admission = $this->subjectLock->holdForAdmission($userId, $organizationId);

                if (SubjectAdmission::Admissible !== $admission) {
                    return false;
                }

                $session = $this->sessions->lockActiveById($current);

                if (!$session instanceof Session || 0 !== \strcasecmp($session->userId(), $userId)) {
                    return false;
                }

                $next = $session->continueIn($nextId->toString(), $organizationId);

                $this->sessions->save($session);
                $this->sessions->save($next);
                $this->eventBus->publish(...$session->pullDomainEvents(), ...$next->pullDomainEvents());

                return true;
            },
        );

        if ($moved) {
            $this->currentSession->set($nextId);
        }

        return $moved;
    }

    /**
     * They named the organization they are already in: the session stays, and nobody has to ask them again.
     */
    public function stay(SessionId $current): void
    {
        $this->transactionManager->transactional(function () use ($current): void {
            $session = $this->sessions->lockActiveById($current);

            if ($session instanceof Session && $session->settleChoice()) {
                $this->sessions->save($session);
            }
        });
    }
}
