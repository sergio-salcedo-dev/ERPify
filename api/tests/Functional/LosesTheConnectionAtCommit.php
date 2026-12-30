<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional;

use Doctrine\DBAL\Connection;

/**
 * The server ends the session while it commits, as a restart or a cut network does, and no answer comes back.
 */
trait LosesTheConnectionAtCommit
{
    /**
     * @template T
     *
     * @param literal-string $write what the transaction that is lost does, `INSERT ON a_table`
     * @param callable(): T  $act
     *
     * @return T
     */
    private function losingTheConnectionAtTheCommitOf(Connection $owner, string $write, callable $act): mixed
    {
        $owner->executeStatement(<<<'SQL'
            CREATE FUNCTION end_the_session() RETURNS trigger LANGUAGE plpgsql SECURITY DEFINER AS $$
            BEGIN PERFORM pg_terminate_backend(pg_backend_pid()); RETURN NULL; END $$
            SQL);
        $owner->executeStatement(
            \sprintf('CREATE CONSTRAINT TRIGGER ends_the_session AFTER %s DEFERRABLE INITIALLY DEFERRED ', $write)
            . 'FOR EACH ROW EXECUTE FUNCTION end_the_session()',
        );

        try {
            return $act();
        } finally {
            $owner->executeStatement('DROP FUNCTION end_the_session() CASCADE');
        }
    }
}
