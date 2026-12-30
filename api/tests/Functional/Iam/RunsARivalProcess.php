<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Iam;

use Doctrine\DBAL\Connection;
use Erpify\Tests\Support\Database\OwnerConnection;
use Symfony\Component\Process\Process;

/**
 * Runs a real use case for a named organization in another process (`Fixtures/act-for-organization.php`), started
 * from inside this one's open transaction, so the interleaving is the one the server reports and not a timed one.
 *
 * @phpstan-require-extends \Symfony\Bundle\FrameworkBundle\Test\KernelTestCase
 */
trait RunsARivalProcess
{
    private const int RIVAL_DEADLINE_SECONDS = 60;

    /**
     * @param string|null $organizationId `null` for an act of the operator that is for no organization
     * @param string|null $actorId        who is signed in on the other side, or nobody for the console
     */
    private function rival(string $act, ?string $organizationId, string $subject, ?string $actorId = null): Process
    {
        return $this->rivalRunning(
            [__DIR__ . '/Fixtures/act-for-organization.php', $act],
            ['organization' => $organizationId, 'subject' => $subject, 'actor' => $actorId],
        );
    }

    /**
     * @param non-empty-list<string> $script and its arguments
     * @param array<string, ?string> $told   on standard input
     */
    private function rivalRunning(array $script, array $told): Process
    {
        $process = new Process(
            [PHP_BINARY, ...$script],
            input: \json_encode($told, JSON_THROW_ON_ERROR),
            timeout: self::RIVAL_DEADLINE_SECONDS,
        );
        $process->start();

        return $process;
    }

    /** Returns once the server reports a session waiting for a lock this connection holds. */
    private function untilItWaitsFor(Connection $connection, Process $rival): void
    {
        $holder = $connection->fetchOne('SELECT pg_backend_pid()');
        $deadline = \microtime(true) + self::RIVAL_DEADLINE_SECONDS;

        while (0 === $this->waitingFor($connection, $holder)) {
            if (!$rival->isRunning()) {
                self::fail('the rival never waited: ' . $this->outcomeOf($rival));
            }

            self::assertLessThan($deadline, \microtime(true), 'the rival never waited');
            \usleep(20_000);
        }
    }

    private function outcomeOf(Process $rival): string
    {
        $rival->wait();

        return \trim($rival->getOutput() . $rival->getErrorOutput());
    }

    private function waitingFor(Connection $connection, mixed $holder): mixed
    {
        return OwnerConnection::beside($connection)->fetchOne(
            'SELECT COUNT(*) FROM pg_stat_activity WHERE CAST(? AS INT) = ANY (pg_blocking_pids(pid))',
            [$holder],
        );
    }
}
