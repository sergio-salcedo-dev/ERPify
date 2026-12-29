<?php

declare(strict_types=1);

namespace Erpify\Tests\Support\RowSecurityReset;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\DriverException;
use Erpify\Kernel;
use Erpify\Shared\Tenancy\Infrastructure\Dbal\RowSecurityOrganization;
use Override;
use PDO;
use RuntimeException;
use Symfony\Component\DependencyInjection\Alias;
use Symfony\Component\DependencyInjection\ContainerBuilder;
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
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 */
final class ProbeKernel extends Kernel
{
    public const string CACHE_DIR = 'ROW_SECURITY_PROBE_CACHE_DIR';

    /** Names how the request is to end, once its organization is on the connection. */
    public const string ENDS_BY = 'X-Probe-Ends-By';

    /**
     * What the request has proven, whom it erases and that it projects: its ending and its last reads run with all.
     */
    public const string PROVEN_KEY = 'X-Probe-Proven-Key';

    /** The answer's header with what the connection held and what the request read. */
    public const string READ = 'X-Probe-Read';

    private const string HELD = "SELECT current_setting('app.organization_id', true)";

    private const string HELD_KEY = "SELECT current_setting('app.proven_key', true)";

    private const string HELD_PEOPLE = "SELECT current_setting('app.erased_people', true)";

    private const string HELD_EVENTS = "SELECT current_setting('app.projected_events', true)";

    /** An event the seed appended to each organization. */
    public const string PROJECTED = 'erpify.backoffice.bank.created';

    /** The name the private service is reachable under. */
    private const string ROW_SECURITY = 'probe.row_security';

    private bool $listening = false;

    /** What the connection held when the request in flight arrived. */
    private mixed $held = null;

    private mixed $heldKey = null;

    private mixed $heldPeople = null;

    private mixed $heldEvents = null;

    /** What the request in flight has proven, once it is asked to end some way. */
    private ?string $provenKey = null;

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

    #[Override]
    protected function build(ContainerBuilder $container): void
    {
        parent::build($container);
        $container->setAlias(self::ROW_SECURITY, new Alias(RowSecurityOrganization::class, true));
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

        $this->held = $this->heldByTheConnection(self::HELD);
        $this->heldKey = $this->heldByTheConnection(self::HELD_KEY);
        $this->heldPeople = $this->heldByTheConnection(self::HELD_PEOPLE);
        $this->heldEvents = $this->heldByTheConnection(self::HELD_EVENTS);
        $this->provenKey = null;

        return parent::handle($request, $type, $catch);
    }

    /** Read under the application's own driver, which would have sent the setting first. */
    private function heldByTheConnection(string $setting): mixed
    {
        $native = $this->connection()->getNativeConnection();
        \assert($native instanceof PDO);
        $held = $native->query($setting);

        return false === $held ? null : $held->fetchColumn();
    }

    private function say(ResponseEvent $event): void
    {
        $this->proven(fn (): mixed => $this->sayWhatIsRead($event));
    }

    private function sayWhatIsRead(ResponseEvent $event): null
    {
        $connection = $this->connection();
        $event->getResponse()->headers->set(self::READ, \json_encode([
            'held' => $this->held,
            'seen' => $connection->fetchOne(self::HELD),
            'heldKey' => $this->heldKey,
            'seenKey' => $connection->fetchOne(self::HELD_KEY),
            'heldPeople' => $this->heldPeople,
            'seenPeople' => $connection->fetchOne(self::HELD_PEOPLE),
            'heldEvents' => $this->heldEvents,
            'seenEvents' => $connection->fetchOne(self::HELD_EVENTS),
            'log' => $connection->fetchOne('SELECT COUNT(DISTINCT tenant_id) FROM event_store'),
            'trail' => $connection->fetchOne('SELECT COUNT(*) FROM audit_log'),
            'sessions' => $connection->fetchOne('SELECT COUNT(*) FROM iam_session'),
            'banks' => $connection->fetchOne('SELECT COUNT(*) FROM bank'),
            'session' => $connection->fetchOne('SELECT pg_backend_pid()'),
        ], JSON_THROW_ON_ERROR));

        return null;
    }

    /**
     * Every ending happens inside a read by a proven key, the reach of an erasure and that of a projection, as well as
     * with the organization on the connection.
     */
    private function endAsAsked(ControllerEvent $event): void
    {
        $this->provenKey = $event->getRequest()->headers->get(self::PROVEN_KEY);
        $this->proven(fn (): null => $this->end($event->getRequest()->headers->get(self::ENDS_BY)));
    }

    private function end(?string $ending): null
    {
        $connection = $this->connection();

        match ($ending) {
            'an exception' => $this->fail(),
            'a transaction left open' => $connection->beginTransaction(),
            'a transaction rolled back' => $this->rollBack($connection),
            'a savepoint rolled back' => $this->rollBackASavepoint($connection),
            'a connection dropped' => $this->drop($connection),
            default => null,
        };

        $connection->fetchOne(self::HELD);

        return null;
    }

    /**
     * With a proven key it is the last statement of every ending: whatever the application says once it has answered
     * is said without the key, and would leave the connection holding none to be found.
     */
    private function queryOnceAnswered(TerminateEvent $event): void
    {
        if (
            null !== $this->provenKey
            || 'a query once answered' === $event->getRequest()->headers->get(self::ENDS_BY)
        ) {
            $this->proven(fn (): mixed => $this->connection()->fetchOne(self::HELD));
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

    /**
     * @param callable(): mixed $statement
     */
    private function proven(callable $statement): void
    {
        if (null === $this->provenKey) {
            $statement();

            return;
        }

        $rowSecurity = $this->getContainer()->get(self::ROW_SECURITY);
        \assert($rowSecurity instanceof RowSecurityOrganization);
        $rowSecurity->reachingRowsNaming(
            [$this->provenKey],
            fn (): mixed => $rowSecurity->provenBy(
                (string) $this->provenKey,
                static fn (): mixed => $rowSecurity->projecting([self::PROJECTED], $statement),
            ),
        );
    }

    private function connection(): Connection
    {
        $connection = $this->getContainer()->get('database_connection');
        \assert($connection instanceof Connection);

        return $connection;
    }
}
