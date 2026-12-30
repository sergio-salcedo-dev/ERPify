<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Gate\TenantIsolation;

use Closure;
use Doctrine\Persistence\ManagerRegistry;
use Erpify\Iam\Identity\Application\SecondStep;
use Erpify\Iam\Identity\Domain\Entity\User;
use Erpify\Iam\Identity\Domain\Repository\UserRepository;
use Erpify\Iam\Identity\Infrastructure\Security\SecurityUser;
use Erpify\Iam\Invitation\Application\AcceptanceProof;
use Erpify\Iam\Invitation\Application\AcceptInvitation;
use Erpify\Iam\Invitation\Domain\Exception\InvalidToken;
use Erpify\Iam\Session\Domain\Entity\Session;
use Erpify\Iam\Session\Domain\Repository\SessionRepository;
use Erpify\Iam\Session\Domain\SessionId;
use Erpify\Iam\Session\Domain\SessionTag;
use Erpify\Shared\Clock\Domain\SystemClock;
use Erpify\Shared\Search\Infrastructure\Persistence\Keyset\CursorCodec;
use Erpify\Shared\Tenancy\Infrastructure\Registry\TenancyDeclaration;
use Erpify\Shared\Uuid\Domain\Uuid;
use Erpify\Tests\Support\TenantRouteProbe;
use Erpify\Tests\Support\TenantRouteRules;
use PHPUnit\Framework\Assert;
use Psr\Container\ContainerInterface;
use RuntimeException;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\Mailer\EventListener\MessageLoggerListener;
use Symfony\Component\Mime\Email;

/**
 * Two organizations and the wire between them and the application: any route of the registry, sent under a session of
 * either, naming the caller's own rows wherever a probe does not name something else.
 *
 * @internal
 *
 * @SuppressWarnings("PHPMD.TooManyPublicMethods") who asks, what they name and what came back, for every probe
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects") the session a request is sent under and the request itself
 */
final class TenantExchange
{
    private readonly TwoOrganizations $organizations;

    private readonly TenantRows $rows;

    private readonly TenantRouteRequests $requests;

    /** @var array{SeededOrganization, SeededOrganization}|null the one that asks, and the one whose data it is */
    private ?array $seeded = null;

    /** @var Closure(): array{SeededOrganization, SeededOrganization} */
    private Closure $seeding;

    /**
     * @param array<string, TenancyDeclaration> $registry
     */
    public function __construct(
        private readonly KernelBrowser $client,
        private readonly ContainerInterface $container,
        private readonly array $registry,
    ) {
        $this->rows = new TenantRows($container);
        $this->organizations = new TwoOrganizations($container, $this->rows);
        $this->requests = new TenantRouteRequests();
        $this->seeding = $this->organizations->seedWithAnotherOrganizationEach(...);
    }

    /**
     * From here on one person asks, of both organizations: signed in to the one where they may do everything, for the
     * rows of the one where they may only read.
     */
    public function asOnePersonInTheirFirst(): void
    {
        $this->seeding = function (): array {
            [$first, $second] = $this->organizations->seedWithOnePersonOfBoth();

            return [$first->askedBy(TwoOrganizations::PERSON), $second];
        };
    }

    /**
     * The other way round: signed in to where they may only read, for the rows of where they may do everything.
     */
    public function asOnePersonInTheirSecond(): void
    {
        $this->seeding = function (): array {
            [$first, $second] = $this->organizations->seedWithOnePersonOfBoth();

            return [$second->askedBy(TwoOrganizations::PERSON), $first->askedBy(TwoOrganizations::PERSON)];
        };
    }

    public function seed(): void
    {
        $this->seeded = ($this->seeding)();
    }

    public function forget(): void
    {
        $this->rows->empty();
    }

    /**
     * The organization whose session asks.
     */
    public function ours(): SeededOrganization
    {
        return $this->bothWays()[0][0];
    }

    /**
     * The organization whose data must not be given away.
     */
    public function theirs(): SeededOrganization
    {
        return $this->bothWays()[0][1];
    }

    /**
     * The caller and the other one, each way.
     *
     * @return array{array{SeededOrganization, SeededOrganization}, array{SeededOrganization, SeededOrganization}}
     */
    public function bothWays(): array
    {
        [$first, $second] = $this->seeded ?? throw new RuntimeException('Nothing is seeded.');

        return [[$first, $second], [$second, $first]];
    }

    /**
     * @param TenantRouteProbe|null $probe the clause under test, whose value is `$named` and not the caller's own
     * @param array<string, mixed>  $query
     */
    public function ask(
        string $route,
        SeededOrganization $caller,
        ?TenantRouteProbe $probe = null,
        ?string $named = null,
        array $query = [],
    ): Exchanged {
        $request = $this->request($route, $caller, $probe, $named, $query);

        // The pages of a walk judge what they show: reading every table around each would only cost time.
        return $this->send($caller, $request, $request->writes() || $probe instanceof TenantRouteProbe);
    }

    /**
     * Sends what has to succeed for its caller, or whatever is concluded from it proves nothing.
     *
     * @param array<string, mixed> $query
     */
    public function succeed(
        string $route,
        SeededOrganization $caller,
        ?TenantRouteProbe $probe = null,
        array $query = [],
    ): Exchanged {
        $named = $probe instanceof TenantRouteProbe ? $caller->value($probe->resource()) : null;
        $exchanged = $this->ask($route, $caller, $probe, $named, $query);

        Assert::assertTrue($exchanged->answer->succeeded(), \sprintf(
            '%s has to succeed for the organization that owns what it names. %s %s: %d %s',
            $route,
            $exchanged->request->method,
            $exchanged->request->uri,
            $exchanged->answer->status,
            \substr($exchanged->answer->body(), 0, 600),
        ));

        return $exchanged;
    }

    public function hasClause(string $route, string $kind): bool
    {
        return \array_any(
            $this->probesOf($route),
            static fn (TenantRouteProbe $probe): bool => $kind === $probe->kind,
        );
    }

    /**
     * Whether the link of the last mail lets in the person who has the account of its address.
     */
    public function acceptsTheLastInvitationMailed(): bool
    {
        $logger = $this->container->get('mailer.message_logger_listener');
        Assert::assertInstanceOf(MessageLoggerListener::class, $logger);
        $mails = $logger->getEvents()->getMessages();
        $mail = $mails[\count($mails) - 1] ?? null;
        Assert::assertInstanceOf(Email::class, $mail, 'No mail was sent.');
        Assert::assertSame(
            1,
            \preg_match('/[0-9a-f-]{36}\.[\w-]+/i', (string) $mail->getTextBody(), $token),
            'The mail carries no token.',
        );

        try {
            $this->service(AcceptInvitation::class)->accept(
                $token[0],
                AcceptanceProof::ofAccount(static fn (string $id): SecondStep => SecondStep::notRequired($id)),
            );
        } catch (InvalidToken) {
            return false;
        }

        return true;
    }

    /**
     * @param array<string, mixed> $query
     */
    private function request(
        string $route,
        SeededOrganization $caller,
        ?TenantRouteProbe $probe,
        ?string $named,
        array $query,
    ): WireRequest {
        $path = [];
        $payload = [];

        foreach ($this->probesOf($route) as $declared) {
            // Under test, or null: the clauses that name a row are then sent the caller's own, and the others nothing.
            $value = (string) $declared === (string) $probe ? (string) $named : null;
            $subject = $declared->subject;

            match (true) {
                TenantRouteProbe::FIXED === $declared->kind => $path[$subject] = $declared->resource(),
                TenantRouteProbe::PATH === $declared->kind => $path[$subject] = $value ?? $caller->value(
                    $declared->resource(),
                ),
                TenantRouteProbe::BODY === $declared->kind => $payload[$subject] = $value ?? $caller->value(
                    $declared->resource(),
                ),
                null === $value => null,
                TenantRouteProbe::ACCEPTS === $declared->kind => $payload[$subject] = $value,
                TenantRouteProbe::QUERY === $declared->kind => $query[$subject] = $value,
                TenantRouteProbe::FILTER === $declared->kind => $query += TenantRouteRequests::filter(
                    $subject,
                    'eq',
                    $value,
                ),
                default => null,
            };
        }

        return $this->requests->to($route, $path, $payload, $query);
    }

    private function send(SeededOrganization $caller, WireRequest $request, bool $compared): Exchanged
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

        $before = $compared ? $this->rows->snapshot(...$this->seeded ?? []) : [];
        $this->client->request($request->method, $request->uri, server: [
            'CONTENT_TYPE' => $request->contentType,
            'HTTP_X_SESSION_TAG' => SessionTag::of(SessionId::fromString((string) $session->getId())),
            'CONTENT_LENGTH' => (string) \strlen((string) $request->content),
        ], content: $request->content);

        $answer = new WireAnswer($this->client->getInternalResponse(), $this->service(CursorCodec::class));
        // Neither a crash nor a spent budget refuses anything on account of whose row it is.
        Assert::assertTrue($answer->status < 500 && 429 !== $answer->status, \sprintf(
            '%s %s answers %d, which judges nothing: %s',
            $request->method,
            $request->uri,
            $answer->status,
            \substr($answer->body(), 0, 600),
        ));

        return new Exchanged(
            $request,
            $answer,
            new RowDifference($before, $compared ? $this->rows->snapshot(...$this->seeded ?? []) : []),
        );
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
