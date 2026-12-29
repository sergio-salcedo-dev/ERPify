<?php

declare(strict_types=1);

namespace Erpify\Shared\Tenancy\Infrastructure\Dbal;

use Doctrine\DBAL\Driver\Connection;

/**
 * Keeps the settings the policies read equal to what {@see RowSecurityOrganization} answers for the work in flight,
 * its organization, its proven key, the people it erases and the events it projects, by comparing them before every
 * statement instead of setting them when a unit of work starts and clearing them when one ends. Whatever differs is
 * sent in one round trip.
 *
 * Nothing has to happen at the end of a request or a message for the next one to be safe, so a listener that never
 * ran, an exception or a killed handler leaves nothing behind: a value may still be on the idle connection, and
 * no statement can run under it.
 *
 * They are session settings because most reads run outside a transaction, where `SET LOCAL` has no effect. PostgreSQL
 * undoes a session setting changed inside a transaction when that transaction, or the savepoint it was changed
 * under, is rolled back, so what the server holds is unknown after any end of one and is sent again. The same is
 * true of a new connection, whose state is a new instance of this class.
 *
 * Two things follow from remembering what was sent. The database session has to be the connection's for as long as
 * the connection lives, so a pooler between them may lend one per session and never per transaction. And a statement
 * is judged by its first keyword, after any comment: SQL that packs several into one string and moves the setting
 * in a later one, or that calls `set_config()`, is not noticed.
 */
final class RowSecuritySetting
{
    public const string NAME = 'app.organization_id';

    public const string PROVEN_KEY = 'app.proven_key';

    public const string ERASED_PEOPLE = 'app.erased_people';

    public const string PROJECTED_EVENTS = 'app.projected_events';

    /** What may stand ahead of the first keyword. */
    private const string LEAD = '(?:\s|--[^\n]*\n|\/\*.*?\*\/)*';

    /** Statements that can move the setting without this class: whatever ends a transaction or resets the session. */
    private const string MOVES_THE_SETTING = '/^' . self::LEAD . '(?:ROLLBACK|COMMIT|END|ABORT|RESET|DISCARD|SET)\b/is';

    /**
     * The one kind of statement an aborted transaction accepts. Nothing may be sent ahead of it, and on its own it
     * touches no row.
     */
    private const string UNWINDS = '/^' . self::LEAD . 'ROLLBACK\b[^;]*;?\s*$/is';

    /** @var array<string, string> what the server is known to hold, by setting; one that is not known is absent */
    private array $held = [];

    public function __construct(
        private readonly Connection $connection,
        private readonly RowSecurityOrganization $organization,
    ) {
    }

    public function alignFor(string $sql): void
    {
        if (1 === \preg_match(self::UNWINDS, $sql)) {
            return;
        }

        $wanted = [
            self::NAME => $this->organization->current(),
            self::PROVEN_KEY => $this->organization->provenKey(),
            self::ERASED_PEOPLE => $this->organization->erasedPeople(),
            self::PROJECTED_EVENTS => $this->organization->projectedEvents(),
        ];
        $moved = \array_diff_assoc($wanted, $this->held);

        if ([] === $moved) {
            return;
        }

        $this->held = [];
        $this->connection->exec(\implode('; ', \array_map(
            fn (string $name, string $value): string => \sprintf(
                'SET %s = %s',
                $name,
                $this->connection->quote($value),
            ),
            \array_keys($moved),
            $moved,
        )));
        $this->held = $wanted;
    }

    public function forget(): void
    {
        $this->held = [];
    }

    public function forgetAfter(string $sql): void
    {
        if (1 === \preg_match(self::MOVES_THE_SETTING, $sql)) {
            $this->forget();
        }
    }
}
