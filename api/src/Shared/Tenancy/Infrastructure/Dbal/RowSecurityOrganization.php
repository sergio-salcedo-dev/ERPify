<?php

declare(strict_types=1);

namespace Erpify\Shared\Tenancy\Infrastructure\Dbal;

use Erpify\Shared\Tenancy\Infrastructure\ScopedTenantContext;
use Erpify\Shared\Uuid\Domain\Uuid;
use InvalidArgumentException;
use LogicException;

/**
 * What the row-level security policies compare a row with for the statement about to run: the organization whose
 * rows the database shows and accepts, which is the one the unit of work acts for unless work that names its own, or
 * names nobody, is running inside {@see actingFor()} or {@see actingForNobody()}; the key of the few rows shown
 * whoever they belong to, inside {@see provenBy()}; the people whose rows in the audit trail and in the event log an
 * erasure has to reach whoever those belong to, inside {@see reachingRowsNaming()}; and the events a projection reads
 * in every organization, inside {@see projecting()}. The four are independent: work in one goes on under what the
 * others name.
 *
 * With none, or with anything that is not a UUID, each answer is the empty string, which every policy reads as
 * "nobody's rows".
 */
final class RowSecurityOrganization
{
    public const string NONE = '';

    /** No character of it has a meaning in the text of a PostgreSQL array, and with a dot no name is its NULL. */
    private const string EVENT_NAME = '/^[a-z0-9_-]+(?:\.[a-z0-9_-]+)+$/D';

    private ?string $named = null;

    /** The organization in context when the work that names its own began. */
    private ?string $outside = null;

    private ?string $provenKey = null;

    /** @var list<string> */
    private array $erasedPeople = [];

    /** @var list<string> */
    private array $projectedEvents = [];

    public function __construct(private readonly ScopedTenantContext $tenant)
    {
    }

    /**
     * @throws LogicException when the organization in context moved inside {@see actingFor()}: the predicate would
     *                        name one organization and the policy another, which match no row and say nothing
     */
    public function current(): string
    {
        $inContext = $this->tenant->organizationIdIfAny();

        if (null !== $this->named && $inContext !== $this->outside) {
            throw new LogicException('Another organization was put in context inside work for a named one.');
        }

        return $this->idOrNone($this->named ?? $inContext);
    }

    public function provenKey(): string
    {
        return $this->idOrNone($this->provenKey);
    }

    /**
     * Runs work on the rows of an organization the caller names, whoever the unit of work acts for. It is for work
     * driven by a record that carries its own organization, as an event of the log does: a projection catches up on
     * every organization's events inside whatever transaction happened to trigger it, a sign-in's included.
     *
     * It moves the database only. {@see \Erpify\Shared\Tenancy\Application\TenantContext} goes on answering what it
     * answered, so the work is statements that take the organization as an argument and never a use case that reads
     * the context: one organization in the predicate and another in the policy match no row, and nothing says so.
     *
     * @template T
     *
     * @param callable(): T $work
     *
     * @return T
     */
    public function actingFor(string $organizationId, callable $work): mixed
    {
        Uuid::ensure($organizationId);

        return $this->naming($organizationId, $work);
    }

    /**
     * Runs the write of a row that belongs to no organization while the unit of work acts for one: a person's image,
     * uploaded in a session of a company that does not own it. The policy of such a table takes a row of nobody only
     * from a connection that acts for nobody, so a write that forgot its organization is refused instead of losing it.
     *
     * The work is that one insert. While it runs the rows of every organization are out of reach, and on most tables an
     * `UPDATE` of one changes nothing and does not say so. A transaction already open goes on: what it wrote and locked
     * stays, and the next statement after this acts for its organization again.
     *
     * @template T
     *
     * @param callable(): T $work
     *
     * @return T
     */
    public function actingForNobody(callable $work): mixed
    {
        return $this->naming(self::NONE, $work);
    }

    /**
     * Runs a read whose caller has proven who a row is about before anybody knows which organization it belongs to:
     * the session a request was admitted with, the person who has just signed in, the invitation of a link. The
     * tables that need it show the row with that id, or about that person, beside those of the organization.
     *
     * It shows and never lets write, lock or delete: only the organization's policy covers those, so whoever goes on
     * to change the row reads its organization here and changes it inside {@see actingFor()}, checking again under
     * the lock what this read decided.
     *
     * The key is never a value of the path, the query or the body of a request that nothing compared with the
     * organization in context: for such an id the statement names the organization and this is not used. The one
     * exception is the id in an invitation's link, whose row answers nothing until the secret beside it verifies.
     *
     * The writer of the event log proves the id of the aggregate it holds the event of. The stream of an event that
     * belongs to nobody is shown to nobody else, and its next version and its repeats are read off it. The same key
     * shows the sessions and memberships of that id, so it is named for that one statement.
     *
     * @template T
     *
     * @param callable(): T $read
     *
     * @return T
     */
    public function provenBy(string $key, callable $read): mixed
    {
        Uuid::ensure($key);

        $outer = $this->provenKey;
        $this->provenKey = $key;

        try {
            return $read();
        } finally {
            $this->provenKey = $outer;
        }
    }

    /**
     * @return string the people an erasure is reaching, as a PostgreSQL array, or the empty string for nobody
     */
    public function erasedPeople(): string
    {
        return [] === $this->erasedPeople ? self::NONE : '{' . \implode(',', $this->erasedPeople) . '}';
    }

    /**
     * Runs work on the rows of the audit trail and of the event log that name a person, whichever organization they
     * belong to and those of none included. An identity is erased from all of them at once, in the transaction of
     * whoever asked, and that may be a request, whose process has no connection the policies do not hold.
     *
     * A row the work rewrites has to stay within reach, or the policy refuses it: name the pseudonym beside the person
     * it replaces.
     *
     * @template T
     *
     * @param non-empty-list<string> $personIds
     * @param callable(): T          $work
     *
     * @return T
     */
    public function reachingRowsNaming(array $personIds, callable $work): mixed
    {
        \array_walk($personIds, static function (string $personId): void {
            Uuid::ensure($personId);
        });

        $outer = $this->erasedPeople;
        $this->erasedPeople = $personIds;

        try {
            return $work();
        } finally {
            $this->erasedPeople = $outer;
        }
    }

    /**
     * @return string the names of the events being projected, as a PostgreSQL array, or the empty string for none
     */
    public function projectedEvents(): string
    {
        return [] === $this->projectedEvents ? self::NONE : '{' . \implode(',', $this->projectedEvents) . '}';
    }

    /**
     * Runs a read of the event log that shows the events of these names whichever organization they belong to. A
     * projection advances one checkpoint over all of them, so an event it is not shown is one it never applies.
     *
     * It shows the whole of each event, and to whoever triggered the projection, a request included. The names are
     * those a registered projector subscribes to and never something a caller sent, none is of an event about a person,
     * and the read is over before the first event is handed on.
     *
     * @template T
     *
     * @param non-empty-list<string> $eventNames
     * @param callable(): T          $read
     *
     * @return T
     */
    public function projecting(array $eventNames, callable $read): mixed
    {
        foreach ($eventNames as $eventName) {
            if (1 !== \preg_match(self::EVENT_NAME, $eventName)) {
                throw new InvalidArgumentException(\sprintf('"%s" is not the name of an event.', $eventName));
            }
        }

        $outer = $this->projectedEvents;
        $this->projectedEvents = $eventNames;

        try {
            return $read();
        } finally {
            $this->projectedEvents = $outer;
        }
    }

    /**
     * @template T
     *
     * @param callable(): T $work
     *
     * @return T
     */
    private function naming(string $organizationId, callable $work): mixed
    {
        $outer = [$this->named, $this->outside];
        [$this->named, $this->outside] = [$organizationId, $this->tenant->organizationIdIfAny()];

        try {
            return $work();
        } finally {
            [$this->named, $this->outside] = $outer;
        }
    }

    private function idOrNone(?string $id): string
    {
        return null !== $id && Uuid::isValid($id) ? $id : self::NONE;
    }
}
