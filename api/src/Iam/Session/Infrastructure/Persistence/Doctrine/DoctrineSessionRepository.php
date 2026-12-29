<?php

declare(strict_types=1);

namespace Erpify\Iam\Session\Infrastructure\Persistence\Doctrine;

use Doctrine\DBAL\Exception as DbalException;
use Doctrine\DBAL\Exception\RetryableException;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\AbstractQuery;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\QueryBuilder;
use Erpify\Iam\Session\Domain\Entity\Session;
use Erpify\Iam\Session\Domain\Enum\SessionStatus;
use Erpify\Iam\Session\Domain\Exception\SessionStoreUnavailable;
use Erpify\Iam\Session\Domain\Repository\SessionRepository;
use Erpify\Iam\Session\Domain\SessionId;
use Erpify\Shared\Clock\Domain\Clock;
use Erpify\Shared\Persistence\Infrastructure\AffectedRows;
use Erpify\Shared\Tenancy\Infrastructure\Dbal\RowSecurityOrganization;
use Override;
use SortDirection as NativeSortDirection;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;

/**
 * Session persistence by COMPOSITION (injected {@see EntityManagerInterface}, no `ServiceEntityRepository`),
 * mirroring {@see \Erpify\Iam\Identity\Infrastructure\Persistence\Doctrine\DoctrineUserRepository}.
 *
 * Two adapter-specific concerns live here:
 *   - the temporal-validity predicate (`status = ACTIVE AND expires_at > now`) is pushed into SQL, so an
 *     expired session is never returned and caducity needs no persisted state. Caducity is decided per query;
 *     the retention sweep is a separate concern that only bounds how long a row which has already stopped
 *     being admissible keeps its `ip`/`device`;
 *   - any DBAL failure on any statement (a lost connection, a statement timeout, an exhausted pool — all
 *     {@see DbalException}) is converted to the domain {@see SessionStoreUnavailable} (→ 503) by
 *     {@see convertingStoreFailure()}, so a store outage lets the gate fail closed instead of leaking a raw
 *     500 — except a lost lock race inside a transaction, which is handed to the transaction's owner (see
 *     there). Every method goes through it — the two reads, the two locked reads, the persist/flush, the two
 *     bulk revokes and the hard delete — because a single request reaches several of them: revoke-others
 *     runs a read and then an UPDATE, and the erasure path admits through `findActiveById` and then deletes through
 *     `deleteAllForUser`. Guarding a subset answers one outage with two different statuses. Every statement
 *     is fixed DQL with no user-supplied fragment, so a DBAL exception here is always infrastructural — a 503
 *     (which still reaches Sentry) is the honest outcome, never masking an application bug. The bulk
 *     revocations are directed DQL UPDATEs (no aggregate hydration, no per-row event).
 *
 * **A session is looked for before anybody is in context**, because it is what puts an organization there, and a
 * person may hold sessions of several. So a row is read by a key the caller has proven, the session of the cookie or
 * the person signed in, and that read is all the key gives. What locks, writes or deletes does it once for each
 * organization the rows belong to, naming it in the statement and under that organization's own policy, and decides
 * again under the lock whatever the first read decided. Several organizations are taken in ascending id order.
 *
 * Its object coupling reaches PHPMD's threshold of 13 by counting the ORM's own vocabulary — the entity
 * manager, the query builder, the lock mode, the sort direction, the DBAL failure it converts — which is what
 * an adapter is for. Splitting the locked read into a second repository to satisfy the metric would put the
 * one set two eviction paths must agree on behind two classes that could drift apart.
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 */
#[AsAlias(SessionRepository::class)]
final readonly class DoctrineSessionRepository implements SessionRepository
{
    private const string USER_ID_FILTER = 's.userId = :userId';

    private const string ORGANIZATION_FILTER = 's.organizationId = :organizationId';

    /**
     * The lifecycle half of admissibility, alone. It is a constant of its own rather than part of
     * {@see andWhereAdmissibleNow()} because the bulk revocation needs exactly this half and not the temporal
     * one: an UPDATE that also required `expires_at > now` would leave an expired-but-active row un-revoked,
     * which is a different set of rows from the one "revoke everything of this user" means.
     *
     * It is therefore shared by a read helper and a write, and that is the one edit to make carefully: broaden
     * it (`s.status IN (:states)`, the natural companion to a third status) and the revocation UPDATE silently
     * changes which rows it flips. Sharing buys agreement on what `ACTIVE` means; it does not license a change
     * of meaning from either side alone.
     */
    private const string ACTIVE_STATUS_FILTER = 's.status = :active';

    private const string UNEXPIRED_FILTER = 's.expiresAt > :now';

    public function __construct(
        private EntityManagerInterface $entityManager,
        private Clock $clock,
        private RowSecurityOrganization $rowSecurity,
    ) {
    }

    #[Override]
    public function save(Session $session): void
    {
        $this->convertingStoreFailure(fn (): mixed => $this->rowSecurity->actingFor(
            $session->organizationId(),
            function () use ($session): null {
                $this->entityManager->persist($session);
                $this->entityManager->flush();

                return null;
            },
        ));
    }

    #[Override]
    public function findActiveById(SessionId $id): ?Session
    {
        $session = $this->convertingStoreFailure(fn (): mixed => $this->rowSecurity->provenBy(
            $id->toString(),
            fn (): mixed => $this->admissibleById($id)->getQuery()->getOneOrNullResult(),
        ));

        return $session instanceof Session ? $session : null;
    }

    /**
     * `SELECT … WHERE id = :id AND <admissible> FOR UPDATE`, once the row has said which organization it is of.
     * PostgreSQL re-checks the predicate against the row a rival committed while this statement waited on it, so a
     * row revoked or deleted in that window is dropped from the result rather than returned. The identity map cannot
     * resurrect it either: a managed instance is handed back only when the locked statement itself matched a row.
     */
    #[Override]
    public function lockActiveById(SessionId $id): ?Session
    {
        $organizationId = $this->convertingStoreFailure(fn (): mixed => $this->rowSecurity->provenBy(
            $id->toString(),
            fn (): mixed => $this->admissibleById($id)
                ->select('s.organizationId')
                ->getQuery()
                ->getOneOrNullResult(AbstractQuery::HYDRATE_SINGLE_SCALAR),
        ));

        if (!\is_string($organizationId)) {
            return null;
        }

        $session = $this->convertingStoreFailure(fn (): mixed => $this->rowSecurity->actingFor(
            $organizationId,
            fn (): mixed => $this->admissibleById($id)
                ->andWhere(self::ORGANIZATION_FILTER)
                ->setParameter('organizationId', $organizationId)
                ->getQuery()
                ->setLockMode(LockMode::PESSIMISTIC_WRITE)
                ->getOneOrNullResult(),
        ));

        return $session instanceof Session ? $session : null;
    }

    #[Override]
    public function findByUserId(string $userId): array
    {
        /** @phpstan-var list<Session> */
        return $this->convertingStoreFailure(function () use ($userId): mixed {
            $queryBuilder = $this->entityManager->createQueryBuilder()
                ->select('s')
                ->from(Session::class, 's')
                ->where(self::USER_ID_FILTER)
                // `created_at` is TIMESTAMP(0), so two sessions minted in the same second tie and the ordering
                // would be whatever the plan yields. The id breaks it: UUID v7 sorts by mint time, so it agrees
                // with "newest first" instead of merely making the sequence arbitrary-but-stable.
                ->orderBy('s.createdAt', NativeSortDirection::Descending)
                ->addOrderBy('s.id', NativeSortDirection::Descending)
                ->setParameter('userId', $userId)
            ;

            $sessions = $this->andWhereAdmissibleNow($queryBuilder)->getQuery();

            return $this->rowSecurity->provenBy($userId, static fn (): mixed => $sessions->getResult());
        });
    }

    /**
     * `SELECT … ORDER BY id FOR UPDATE`: PostgreSQL applies the row locks after the sort, so the rows are
     * acquired in id order within each organization, and a row another transaction revokes while this one waits on
     * it is re-checked against `status = ACTIVE` when the wait ends and dropped from the result rather than returned
     * stale.
     */
    #[Override]
    public function lockActiveForUser(string $userId, ?string $organizationId = null): array
    {
        /** @var list<list<string>> $ids */
        $ids = $this->inEachOrganizationOf($userId, fn (string $each): mixed => $this->entityManager
            ->createQueryBuilder()
            ->select('s.id')
            ->from(Session::class, 's')
            ->where(self::USER_ID_FILTER)
            ->andWhere(self::ORGANIZATION_FILTER)
            ->andWhere(self::ACTIVE_STATUS_FILTER)
            ->orderBy('s.id', NativeSortDirection::Ascending)
            ->setParameter('userId', $userId)
            ->setParameter('organizationId', $each)
            ->setParameter('active', SessionStatus::ACTIVE->value)
            ->getQuery()
            ->setLockMode(LockMode::PESSIMISTIC_WRITE)
            ->getSingleColumnResult(), $organizationId);

        return \array_map(SessionId::fromString(...), \array_merge(...$ids));
    }

    #[Override]
    public function revokeOthersForUser(string $userId, SessionId $currentSessionId): int
    {
        return $this->bulkRevokeActive($userId, $currentSessionId);
    }

    #[Override]
    public function revokeAllForUser(string $userId): int
    {
        return $this->bulkRevokeActive($userId, null);
    }

    #[Override]
    public function deleteAllForUser(string $userId, ?string $organizationId = null): int
    {
        return $this->affectedInEachOrganizationOf(
            $userId,
            fn (string $each): mixed => $this->entityManager->createQueryBuilder()
                ->delete(Session::class, 's')
                ->where(self::USER_ID_FILTER)
                ->andWhere(self::ORGANIZATION_FILTER)
                ->setParameter('userId', $userId)
                ->setParameter('organizationId', $each)
                ->getQuery()
                ->execute(),
            $organizationId,
        );
    }

    /**
     * Directed UPDATE flipping every currently-active session of the user to `REVOKED` (optionally excluding
     * the one in hand). Runs as SQL without hydrating the aggregates — the bulk path never needs their events.
     *
     * @return int the number of rows flipped
     */
    private function bulkRevokeActive(string $userId, ?SessionId $except): int
    {
        $now = $this->clock->now();

        return $this->affectedInEachOrganizationOf(
            $userId,
            function (string $organizationId) use ($userId, $except, $now): mixed {
                $queryBuilder = $this->entityManager->createQueryBuilder()
                    ->update(Session::class, 's')
                    ->set('s.status', ':revoked')
                    ->set('s.revokedAt', ':now')
                    ->set('s.updatedAt', ':now')
                    ->where(self::USER_ID_FILTER)
                    ->andWhere(self::ORGANIZATION_FILTER)
                    ->andWhere(self::ACTIVE_STATUS_FILTER)
                    ->setParameter('revoked', SessionStatus::REVOKED->value)
                    ->setParameter('active', SessionStatus::ACTIVE->value)
                    ->setParameter('now', $now)
                    ->setParameter('userId', $userId)
                    ->setParameter('organizationId', $organizationId)
                ;

                if ($except instanceof SessionId) {
                    $queryBuilder->andWhere('s.id != :current')->setParameter('current', $except->toString());
                }

                return $queryBuilder->getQuery()->execute();
            },
        );
    }

    /**
     * @param callable(string): mixed $statement given the organization it runs for
     * @param string|null             $only      the one organization to run it for, instead of each of theirs
     */
    private function affectedInEachOrganizationOf(string $userId, callable $statement, ?string $only = null): int
    {
        return \array_sum(\array_map(
            AffectedRows::from(...),
            $this->inEachOrganizationOf($userId, $statement, $only),
        ));
    }

    /**
     * Runs a statement for each organization the person holds a session of, in ascending id order so two callers
     * working on one person take their rows in the same sequence. The list is read before the first of them, and a
     * session minted in an organization that was not on it is not reached: the caller that has to exclude one holds
     * the person's own row, which every sign-in takes first.
     *
     * @param callable(string): mixed $statement given the organization it runs for
     * @param string|null             $only      the one organization to run it for, instead of each of theirs
     *
     * @return list<mixed> what each run answered
     */
    private function inEachOrganizationOf(string $userId, callable $statement, ?string $only = null): array
    {
        $answers = [];

        foreach (null === $only ? $this->organizationsOf($userId) : [$only] as $organizationId) {
            $answers[] = $this->convertingStoreFailure(fn (): mixed => $this->rowSecurity->actingFor(
                $organizationId,
                static fn (): mixed => $statement($organizationId),
            ));
        }

        return $answers;
    }

    /**
     * @return list<string>
     */
    private function organizationsOf(string $userId): array
    {
        /** @var list<string> */
        return $this->convertingStoreFailure(fn (): mixed => $this->rowSecurity->provenBy(
            $userId,
            fn (): mixed => $this->entityManager->createQueryBuilder()
                ->select('DISTINCT s.organizationId')
                ->from(Session::class, 's')
                ->where(self::USER_ID_FILTER)
                ->orderBy('s.organizationId', NativeSortDirection::Ascending)
                ->setParameter('userId', $userId)
                ->getQuery()
                ->getSingleColumnResult(),
        ));
    }

    /**
     * Runs a statement against the store and converts any DBAL failure — a lost connection, a statement
     * timeout, an exhausted pool, all {@see DbalException} — into the domain {@see SessionStoreUnavailable}
     * (→ 503).
     *
     * EVERY statement in this adapter goes through it, so one outage cannot produce two answers. Two request
     * shapes reach more than one: `POST /sessions/revoke-others` runs the listing read and then the UPDATE,
     * and the identity erasure admits through `findActiveById` before `PurgeUserSessions` reaches
     * `deleteAllForUser`. With either write unguarded, which status the caller receives for a single outage
     * would depend on which statement the connection happened to die on — 503 from the read, a raw 500 from
     * the write. A conversion written per method is exactly the shape somebody adds to a second statement and
     * forgets on a third, which is what this adapter did with three of its six until the omission was read
     * against the universal its own docblock already claimed.
     *
     * **It takes the whole statement as a callable rather than guarding a body from outside, because what
     * must be guarded is the EXECUTION and nothing places it there but the caller.**
     * `EntityManager::createQueryBuilder()` only news up a `QueryBuilder`: it opens no connection and can raise
     * nothing this converts. The outage arises where the query runs — `getOneOrNullResult()` / `getResult()`,
     * which reach `EntityManager::createQuery()` and then the driver — or, for `save()`, at the `flush()` and
     * never at the `persist()`. Handing the statement in means the execution cannot end up outside the guard
     * while the guard still looks present.
     *
     * **A lost lock race inside a transaction is not an outage, and is not converted.** DBAL marks a deadlock
     * or a serialization failure {@see RetryableException}, and the transaction manager that opened the
     * transaction turns exactly that marker into the retryable 503 `transient-transaction-failure`. Converting it
     * here first would hide the marker from the manager, so the caller would read a lock-order race — which
     * the two locked reads are the statements here able to lose — as the session store being down.
     * Outside a transaction there is no such owner, and the outage conversion stands.
     *
     * @param callable(): mixed $statement
     */
    private function convertingStoreFailure(callable $statement): mixed
    {
        try {
            return $statement();
        } catch (RetryableException $retryableException) {
            if ($this->entityManager->getConnection()->isTransactionActive()) {
                throw $retryableException;
            }

            throw SessionStoreUnavailable::storeUnreachable($retryableException);
        } catch (DbalException $dbalException) {
            throw SessionStoreUnavailable::storeUnreachable($dbalException);
        }
    }

    /**
     * The by-id read both {@see findActiveById()} and {@see lockActiveById()} start from, so the two cannot come to
     * disagree on which row is admissible.
     */
    private function admissibleById(SessionId $id): QueryBuilder
    {
        return $this->andWhereAdmissibleNow(
            $this->entityManager->createQueryBuilder()
                ->select('s')
                ->from(Session::class, 's')
                ->where('s.id = :id')
                ->setParameter('id', $id->toString()),
        );
    }

    /**
     * Adds the full admissibility rule — `status = ACTIVE AND expires_at > now` — and its two bindings to a
     * builder the caller has already created. The two reads share it so a change to the rule (a grace window
     * on expiry, say) cannot land on one of them and not the other.
     *
     * It takes a builder rather than returning one because the two callers differ in what comes before this
     * clause: one selects by primary key, the other filters by user and imposes an order. Handing each its own
     * builder keeps that difference where it belongs and leaves this method with one job.
     *
     * The alias stays baked into the constants rather than threaded as a parameter — this adapter has exactly
     * one (`s`), which is the choice {@see USER_ID_FILTER} already encodes, and a parameter every call site
     * fills with the same literal buys nothing until a second alias exists.
     */
    private function andWhereAdmissibleNow(QueryBuilder $queryBuilder): QueryBuilder
    {
        return $queryBuilder
            ->andWhere(self::ACTIVE_STATUS_FILTER)
            ->andWhere(self::UNEXPIRED_FILTER)
            ->setParameter('active', SessionStatus::ACTIVE->value)
            ->setParameter('now', $this->clock->now())
        ;
    }
}
