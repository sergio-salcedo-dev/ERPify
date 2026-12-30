<?php

declare(strict_types=1);

namespace Erpify\Iam\Identity\Infrastructure\Messenger\Maintenance;

use Override;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Scheduler\Attribute\AsSchedule;
use Symfony\Component\Scheduler\RecurringMessage;
use Symfony\Component\Scheduler\Schedule;
use Symfony\Component\Scheduler\ScheduleProviderInterface;
use Symfony\Contracts\Cache\CacheInterface;

/**
 * Identity-owned maintenance schedule, carrying ten recurring jobs: a reconciliation of the places that hold
 * a person's id against the identities still alive, the sweep that tells the owner of a locked identity that
 * it is locked, the sweep that alerts the other active administrators when an administrator was locked out, the sweep
 * that sends the notices an enabled second factor's row owes its owner (a locked second step,
 * refusals an accepted code cleared, a recovery code used), the delivery of the alerts the other administrators are
 * owed in rows of their own (a second step that locked, an administrator's factor reset), the hourly alarm on one
 * owed for a day, an inspection of the identity rows the authentication path reads without complaint, the retention
 * sweep over the session registry, the sweep that ends the invitations nobody accepted in time, and the re-sweep of
 * recently erased subjects. It gets its own `scheduler_identity_maintenance` transport — wired into the
 * `scheduler_worker` (prod) and folded into the `messenger_worker` (dev) `messenger:consume` commands.
 *
 * Each tick joins this schedule rather than minting one of its own, and the boundary argument below is what
 * decides it: a separate provider per job would buy a transport to wire, a pairing for the compose gate to
 * check and a way to ship dead — once per job, for no isolation anyone needs. Two pairs write a table they share,
 * each by columns or predicates of its own: the session prune and the re-sweep both delete from `iam_session`, and
 * the owners' lockout notice and the administrators' lockout alert both stamp `identity_user`, each its own window.
 * The reconciliation reads every person-reference source, and the stored-identity inspection reads `identity_user`.
 * The three mail sweeps share the worker with every other schedule, so each stops at a wall-clock
 * {@see \Erpify\Iam\Identity\Application\MailSweepBudget} and leaves what it did not reach owed.
 *
 * A schedule of its own rather than more messages on the audit one, and the reason is a boundary rather
 * than the framework's one-provider-per-name rule: all but the session prune and the invitation sweep are
 * `Iam/Identity`'s — it is the context that can say whether an id still names a live person, the one that owns the
 * lockout and the second factor, and the one that knows what a readable identity row looks like — and hanging them off
 * `Shared/Audit`'s schedule would make a shared capability the owner of an identity concern.
 *
 * **The session prune is the exception to that ownership argument, and it is argued rather than assumed.**
 * The sweep belongs to `Iam/Session`, so on ownership alone it would earn a provider of its own. What decides
 * against one is cost measured against isolation nobody needs: a second provider mints a
 * `scheduler_session_maintenance` transport, which then has to be named in the `messenger:consume` command of
 * BOTH root compose files and paired to the right service in each, or it compiles, registers and ships dead
 * with every gate green. That is four edits and a new way to fail silently, bought for one daily tick whose
 * only collaborator is a published use case this context already consumes three times over. Joining here
 * mints no transport at all. The cost of joining is that no gate sees the tick — `php.lint.schedule-consumption`
 * is satisfied by the transport that already exists — so its unit test's assertion is the only thing that
 * fails when the tick is dropped, and that is where the guarantee lives. The invitation sweep is `Iam/Invitation`'s and
 * joins on the same argument.
 *
 * **The periods are set by what each check observes, not by symmetry.** The reconciliation looks for a
 * missed erasure, which is durable rather than transient: a shorter period would re-ask a question whose
 * answer only changes when an erasure runs, and the repair is an operator action that does not happen within
 * the hour anyway. The stored-identity inspection observes the same kind of state — a role value outside the
 * enum or a credential the authentication path cannot read stays wrong until someone repairs the row — so it
 * shares that cadence. The lockout sweep reports a lock that lives fifteen minutes
 * ({@see \Erpify\Iam\Identity\Domain\Entity\User::LOCK_DURATION}), so a daily tick would usually report an
 * attack that had already run its course. The administrators' lockout alert shares those five minutes because it
 * reports the same lock to its second audience, and the delivery of the owed alerts because it reports the
 * second-step lock to that audience. The second-step notice sweep shares that five minutes for the same reason seen
 * from the owner's side: a lock or a cleared run of refusals is news about an attack in progress, and a notice that
 * arrives a day later reports one that has finished. The overdue alarm is hourly, as the dead-letter one is: each
 * notice it reads remembers when it was last reported, so a replay repeats nothing. The session prune is daily for a
 * third reason again — not what it observes but what it removes: its windows are 30 and 90 days, so the finest
 * cadence that changes any outcome is a day, and anything shorter would re-run a DELETE that matched nothing. The
 * erasure re-sweep is the one whose period is a product decision rather than a derivation: it bounds how long a row a
 * late writer committed can name an erased subject, and it was set at five minutes together with the window
 * ({@see \Erpify\Iam\Identity\Domain\Entity\ErasureResweep::WINDOW}) it ticks through.
 *
 * A missed tick is caught up rather than dropped (the generator yields one message per elapsed period), so an
 * outage is followed by a burst of sweeps. That is harmless for each of them and deliberately not
 * special-cased, though for different reasons: the lockout sweep carries no payload and its suppression stamp
 * is persisted, so replaying it produces candidate queries and no additional mail — the administrators' alert alike,
 * and the owed alerts, each discharged by deleting the row it delivered;
 * the second-step sweep is the
 * same, its candidates being exactly the rows whose notice is not stamped yet, and each stamp discharging only
 * what its mail reported; while the reconciliation
 * and the stored-identity inspection are read-only and idempotent — a replay repeats their queries and, if
 * the finding still stands, its log line. The prune and the re-sweep are the two that write, and both are
 * idempotent in the stronger sense: a second run at the same instant matches nothing, because the first
 * already deleted or rewrote everything it selects. An outage longer than the re-sweep window loses nothing
 * either — a subject's row is forgotten only by the tick that sweeps it, so a closed window still gets its
 * last pass.
 *
 * **`stateful()` is what makes "daily" true, and without it the period is a claim the deployment cannot
 * keep.** A schedule with no persisted state builds its checkpoint in process memory, so the first run date
 * is computed from the moment the worker booted — `now + 1 day`. Both workers run `messenger:consume`
 * under `--time-limit=3600` with `restart: unless-stopped`, so the process is replaced every hour and the
 * clock restarts with it: the next tick is permanently ~23 hours beyond the life of the process meant to
 * emit it, and a daily schedule never fires at all while every gate stays green.
 *
 * **Surviving the restart is not enough; it has to survive the DEPLOY, and that is why the pool is named
 * rather than autowired.** The `app` pool is the filesystem adapter, and in production its backing store is
 * the container's own writable layer — no service mounts a volume over `var/cache` there. A deploy therefore
 * recreates the container with an empty checkpoint, `Checkpoint::acquire()` seeds it to `now`, and the period
 * is anchored at that instant. The delay is not one period paid once: at a deploy cadence of one period or
 * less the tick is re-anchored before it ever comes due and never fires.
 * `cache.scheduler_checkpoint` is Postgres-backed and outlives the container; the measurement is in
 * `cache.yaml`. `NotifyLockedIdentitiesMessage`, `AlertAdministratorsOfLockoutsMessage`,
 * `NotifySecondStepNoticesMessage`, `DeliverOwedAdministratorAlertsMessage` and `ResweepErasedSubjectsMessage` are
 * the members of this schedule the defect
 * spares, their five-minute period being far shorter than any deploy.
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects") one message for each recurring job
 */
#[AsSchedule('identity_maintenance')]
final readonly class IdentityMaintenanceSchedule implements ScheduleProviderInterface
{
    /**
     * The one cadence two members share on purpose: the reconciliation and the stored-identity inspection
     * both observe state that stays wrong until an operator repairs it, so they are re-asked at the same
     * pace and move together. The sweeps of ended access tick daily as well, for an unrelated reason, and
     * have a period of their own so that retuning these two never retunes them.
     */
    private const string DURABLE_STATE_PERIOD = '1 day';

    /** The pace of the sweeps that clear access that has ended: retired sessions and expired invitations. */
    private const string ENDED_ACCESS_PERIOD = '1 day';

    /**
     * The pace the notice sweeps share on purpose: each reports a state change that is news only while it
     * is fresh, so they are retuned together. The erased-subject resweep happens to tick every five minutes as
     * well, for an unrelated reason, and spells its own period so that retuning the notices never retunes it.
     */
    private const string NOTICE_PERIOD = '5 minutes';

    public function __construct(
        #[Autowire(service: 'cache.scheduler_checkpoint')]
        private CacheInterface $checkpointState,
    ) {
    }

    #[Override]
    public function getSchedule(): Schedule
    {
        return (new Schedule())
            ->stateful($this->checkpointState)
            ->add(RecurringMessage::every(self::DURABLE_STATE_PERIOD, new ReconcilePersonReferencesMessage()))
            ->add(RecurringMessage::every(self::NOTICE_PERIOD, new NotifyLockedIdentitiesMessage()))
            ->add(RecurringMessage::every(self::NOTICE_PERIOD, new AlertAdministratorsOfLockoutsMessage()))
            ->add(RecurringMessage::every(self::NOTICE_PERIOD, new NotifySecondStepNoticesMessage()))
            ->add(RecurringMessage::every(self::NOTICE_PERIOD, new DeliverOwedAdministratorAlertsMessage()))
            ->add(RecurringMessage::every('1 hour', new ReportOverdueNoticesMessage()))
            ->add(RecurringMessage::every(self::DURABLE_STATE_PERIOD, new InspectStoredIdentityMessage()))
            ->add(RecurringMessage::every(self::ENDED_ACCESS_PERIOD, new PruneRetiredSessionsMessage()))
            ->add(RecurringMessage::every(self::ENDED_ACCESS_PERIOD, new EndExpiredInvitationsMessage()))
            ->add(RecurringMessage::every('5 minutes', new ResweepErasedSubjectsMessage()))
        ;
    }
}
