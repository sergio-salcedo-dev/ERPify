<?php

declare(strict_types=1);

namespace Erpify\Tests\Support\RowSecurityReset;

use Doctrine\DBAL\Connection;
use Erpify\Kernel;
use Override;
use PDO;
use RuntimeException;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ControllerEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * The application, with one address more: it answers what the database connection of this worker was left holding by
 * the request before, and then what a request of nobody reads on it.
 */
final class ProbeKernel extends Kernel
{
    public const string PATH = '/__probe';

    public const string CACHE_DIR = 'ROW_SECURITY_PROBE_CACHE_DIR';

    /** Names how the request is to end, once its organization is on the connection. */
    public const string ENDS_BY = 'X-Probe-Ends-By';

    private const string HELD = "SELECT current_setting('app.organization_id', true)";

    private bool $listening = false;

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

        if (self::PATH === $request->getPathInfo()) {
            return new JsonResponse($this->whatNobodyReads());
        }

        if (!$this->listening) {
            $this->listening = true;
            $dispatcher = $this->getContainer()->get('event_dispatcher');
            \assert($dispatcher instanceof EventDispatcherInterface);
            $dispatcher->addListener(KernelEvents::CONTROLLER, $this->endAsAsked(...));
        }

        return parent::handle($request, $type, $catch);
    }

    /**
     * @return array<string, mixed>
     */
    private function whatNobodyReads(): array
    {
        $connection = $this->connection();
        $native = $connection->getNativeConnection();
        \assert($native instanceof PDO);
        $held = $native->query(self::HELD);

        return [
            // Read under the application's own driver, which would have sent the setting first.
            'held' => false === $held ? null : $held->fetchColumn(),
            'seen' => $connection->fetchOne(self::HELD),
            'banks' => $connection->fetchOne('SELECT COUNT(*) FROM bank'),
            'session' => $connection->fetchOne('SELECT pg_backend_pid()'),
        ];
    }

    private function endAsAsked(ControllerEvent $event): void
    {
        $end = $event->getRequest()->headers->get(self::ENDS_BY);
        $connection = $this->connection();

        if ('a transaction left open' === $end) {
            $connection->beginTransaction();
        }

        $connection->fetchOne('SELECT 1');

        if ('an exception' === $end) {
            throw new RuntimeException('The probe asked for it.');
        }
    }

    private function connection(): Connection
    {
        $connection = $this->getContainer()->get('database_connection');
        \assert($connection instanceof Connection);

        return $connection;
    }
}
