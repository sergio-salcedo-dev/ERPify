<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Gate\TenantIsolation;

use Doctrine\DBAL\Connection;
use Doctrine\Persistence\ManagerRegistry;
use Erpify\Iam\Identity\Domain\Entity\User;
use Erpify\Iam\Identity\Domain\Repository\UserRepository;
use Erpify\Iam\Identity\Infrastructure\Security\SecurityUser;
use Erpify\Iam\Session\Domain\Entity\Session;
use Erpify\Iam\Session\Domain\Repository\SessionRepository;
use Erpify\Shared\Clock\Domain\SystemClock;
use Erpify\Shared\Search\Infrastructure\Persistence\Keyset\CursorCodec;
use Erpify\Shared\Uuid\Domain\Uuid;
use Erpify\Tests\Support\TenancyDeclaration;
use Erpify\Tests\Support\TenantRouteProbe;
use Erpify\Tests\Support\TenantRouteRules;
use PHPUnit\Framework\Assert;
use Psr\Container\ContainerInterface;
use RuntimeException;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;

/**
 * Two organizations and the wire between them and the application: any route of the registry, sent under a session of
 * either, naming the caller's own rows wherever a probe does not name something else.
 *
 * @internal
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects") the session a request is sent under and the request itself
 */
final class TenantExchange
{
    private readonly TwoOrganizations $organizations;

    private readonly TenantRouteRequests $requests;

    /** @var array{SeededOrganization, SeededOrganization}|null */
    private ?array $seeded = null;

    /**
     * @param array<string, TenancyDeclaration> $registry
     */
    public function __construct(
        private readonly KernelBrowser $client,
        private readonly ContainerInterface $container,
        private readonly array $registry,
    ) {
        $this->organizations = new TwoOrganizations($container);
        $this->requests = new TenantRouteRequests();
    }

    public function seed(): void
    {
        $this->seeded = $this->organizations->seed();
    }

    public function forget(): void
    {
        $this->organizations->forget();
    }

    /**
     * The organization whose session asks.
     */
    public function ours(): SeededOrganization
    {
        return $this->seeded[0] ?? throw new RuntimeException('Nothing is seeded.');
    }

    /**
     * The organization whose data must not be given away.
     */
    public function theirs(): SeededOrganization
    {
        return $this->seeded[1] ?? throw new RuntimeException('Nothing is seeded.');
    }

    /**
     * @return list<string>
     */
    public function theirRows(): array
    {
        return $this->organizations->rowsOf($this->theirs());
    }

    /**
     * @param array<string, string> $parameters
     */
    public function fetchOne(string $sql, array $parameters): mixed
    {
        return $this->service(Connection::class)->fetchOne($sql, $parameters);
    }

    /**
     * @param TenantRouteProbe|null $probe the clause under test, whose value is `$named` and not the caller's own
     * @param array<string, string> $query
     */
    public function ask(
        string $route,
        SeededOrganization $caller,
        ?TenantRouteProbe $probe = null,
        ?string $named = null,
        array $query = [],
    ): WireAnswer {
        return $this->send($caller, $this->request($route, $caller, $probe, $named, $query));
    }

    /**
     * Sends what has to succeed for its caller, or whatever is concluded from it proves nothing.
     *
     * @param array<string, string> $query
     * @param array<string, string> $payload
     */
    public function succeed(
        string $route,
        SeededOrganization $caller,
        array $query = [],
        array $payload = [],
    ): WireAnswer {
        $request = $this->request($route, $caller, query: $query, payload: $payload);
        $answer = $this->send($caller, $request);
        Assert::assertTrue($answer->succeeded(), \sprintf(
            '%s has to succeed for the organization that owns what it names. %s %s: %d %s',
            $route,
            $request->method,
            $request->uri,
            $answer->status,
            \substr($answer->body(), 0, 600),
        ));

        return $answer;
    }

    public function writes(string $route): bool
    {
        return $this->request($route, $this->ours())->writes();
    }

    /**
     * @param array<string, string> $query
     * @param array<string, string> $payload
     */
    private function request(
        string $route,
        SeededOrganization $caller,
        ?TenantRouteProbe $probe = null,
        ?string $named = null,
        array $query = [],
        array $payload = [],
    ): WireRequest {
        $path = [];

        foreach ($this->probesOf($route) as $declared) {
            $value = (string) $declared === (string) $probe ? (string) $named : null;

            if (TenantRouteProbe::PATH === $declared->kind) {
                $path[$declared->subject] = $value ?? $caller->value($declared->value);
            } elseif (TenantRouteProbe::FIXED === $declared->kind) {
                $path[$declared->subject] = $declared->value;
            } elseif (TenantRouteProbe::BODY === $declared->kind) {
                $payload[$declared->subject] = $value ?? $caller->value($declared->value);
            } elseif (TenantRouteProbe::ACCEPTS === $declared->kind && null !== $value) {
                $payload[$declared->subject] = $value;
            }
        }

        return $this->requests->to($route, $path, $payload, $query);
    }

    private function send(SeededOrganization $caller, WireRequest $request): WireAnswer
    {
        // A refused write closes the manager, and the session of the next request is saved before that request resets
        // it.
        $this->service(ManagerRegistry::class)->resetManager();

        $user = $this->service(UserRepository::class)->findById($caller->administratorId);
        Assert::assertInstanceOf(User::class, $user);
        $this->client->loginUser(new SecurityUser($user), 'main');

        $session = Session::start(
            Uuid::generate(),
            $caller->administratorId,
            $caller->id,
            'Isolation harness',
            '127.0.0.1',
            SystemClock::now()->modify('+1 day'),
        );
        $session->pullDomainEvents();
        $this->service(SessionRepository::class)->save($session);

        $httpSession = $this->client->getSession();
        Assert::assertInstanceOf(\Symfony\Component\HttpFoundation\Session\SessionInterface::class, $httpSession);
        $httpSession->set('iamSessionId', $session->getId());
        $httpSession->save();

        $this->client->request($request->method, $request->uri, server: [
            'CONTENT_TYPE' => $request->contentType,
            'CONTENT_LENGTH' => (string) \strlen((string) $request->content),
        ], content: $request->content);

        return new WireAnswer($this->client->getInternalResponse(), $this->service(CursorCodec::class));
    }

    /**
     * @return list<TenantRouteProbe>
     */
    private function probesOf(string $route): array
    {
        return TenantRouteRules::probes(
            $this->registry[$route] ?? throw new RuntimeException($route . ' has no line.'),
        );
    }

    /**
     * @template T of object
     *
     * @param class-string<T> $id
     *
     * @return T
     */
    private function service(string $id): object
    {
        $service = $this->container->get($id);

        return $service instanceof $id ? $service : throw new RuntimeException($id . ' is not a service.');
    }
}
