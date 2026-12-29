<?php

declare(strict_types=1);

namespace Erpify\Tests\Support\RowSecurityReset;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\DriverException;
use Erpify\Kernel;
use Override;
use PDO;
use RuntimeException;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ControllerEvent;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\Event\TerminateEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * The application, whose every answer also says what its database connection held when the request arrived and what
 * the request reads on it, and whose requests can be asked to end badly. The request goes through the whole of
 * HttpKernel, and nothing here resets a service: what is reset is what the application resets.
 */
final class ProbeKernel extends Kernel
{
    public const string CACHE_DIR = 'ROW_SECURITY_PROBE_CACHE_DIR';

    /** Names how the request is to end, once its organization is on the connection. */
    public const string ENDS_BY = 'X-Probe-Ends-By';

    /** The answer's header with what the connection held and what the request read. */
    public const string READ = 'X-Probe-Read';

    private const string HELD = "SELECT current_setting('app.organization_id', true)";

    private bool $listening = false;

    /** What the connection held when the request in flight arrived. */
    private mixed $held = null;

    #[Override]
    public function getCacheDir(): string
    {
        return (string) \getenv(self::CACHE_DIR);
    }

    #[Override]
    public function getLogDir(): string
    {
        return $this->getCacheDir() . '/log';
    }

    #[Override]
    public function getProjectDir(): string
    {
        return \dirname(__DIR__, 3);
    }

    /**
     * @SuppressWarnings("PHPMD.BooleanArgumentFlag") the signature is the kernel's
     */
    #[Override]
    public function handle(
        Request $request,
        int $type = self::MAIN_REQUEST,
        bool $catch = true,
    ): Response {
        $this->boot();

        if (!$this->listening) {
            $this->listening = true;
            $dispatcher = $this->getContainer()->get('event_dispatcher');
            \assert($dispatcher instanceof EventDispatcherInterface);
            $dispatcher->addListener(KernelEvents::CONTROLLER, $this->endAsAsked(...));
            $dispatcher->addListener(KernelEvents::RESPONSE, $this->say(...));
            $dispatcher->addListener(KernelEvents::TERMINATE, $this->queryOnceAnswered(...));
        }

        $this->held = $this->heldByTheConnection();

        return parent::handle($request, $type, $catch);
    }

    /** Read under the application's own driver, which would have sent the setting first. */
    private function heldByTheConnection(): mixed
    {
        $native = $this->connection()->getNativeConnection();
        \assert($native instanceof PDO);
        $held = $native->query(self::HELD);

        return false === $held ? null : $held->fetchColumn();
    }

    private function say(ResponseEvent $event): void
    {
        $connection = $this->connection();
        $event->getResponse()->headers->set(self::READ, \json_encode([
            'held' => $this->held,
            'seen' => $connection->fetchOne(self::HELD),
            'banks' => $connection->fetchOne('SELECT COUNT(*) FROM bank'),
            'session' => $connection->fetchOne('SELECT pg_backend_pid()'),
        ], JSON_THROW_ON_ERROR));
    }

    private function endAsAsked(ControllerEvent $event): void
    {
        $connection = $this->connection();

        match ($event->getRequest()->headers->get(self::ENDS_BY)) {
            'an exception' => $this->fail(),
            'a transaction left open' => $connection->beginTransaction(),
            'a transaction rolled back' => $this->rollBack($connection),
            'a savepoint rolled back' => $this->rollBackASavepoint($connection),
            'a connection dropped' => $this->drop($connection),
            default => null,
        };

        $connection->fetchOne(self::HELD);
    }

    private function queryOnceAnswered(TerminateEvent $event): void
    {
        if ('a query once answered' === $event->getRequest()->headers->get(self::ENDS_BY)) {
            $this->connection()->fetchOne(self::HELD);
        }
    }

    private function fail(): never
    {
        $this->connection()->fetchOne(self::HELD);

        throw new RuntimeException('The probe asked for it.');
    }

    private function rollBack(Connection $connection): void
    {
        $connection->beginTransaction();
        $connection->fetchOne(self::HELD);
        $connection->rollBack();
    }

    private function rollBackASavepoint(Connection $connection): void
    {
        $connection->beginTransaction();
        $connection->createSavepoint('probe');
        $connection->fetchOne(self::HELD);
        $connection->rollbackSavepoint('probe');
        $connection->fetchOne(self::HELD);
        $connection->commit();
    }

    /** The server ends the session, and the next statement opens another one. */
    private function drop(Connection $connection): void
    {
        try {
            $connection->fetchOne('SELECT pg_terminate_backend(pg_backend_pid())');
        } catch (DriverException) {
            $connection->close();
        }
    }

    private function connection(): Connection
    {
        $connection = $this->getContainer()->get('database_connection');
        \assert($connection instanceof Connection);

        return $connection;
    }
}
