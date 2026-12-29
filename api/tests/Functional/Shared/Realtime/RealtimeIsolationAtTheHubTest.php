<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Shared\Realtime;

use CurlHandle;
use Doctrine\DBAL\Connection;
use Erpify\Tests\Functional\Gate\TenantIsolation\SeededOrganization;
use Erpify\Tests\Functional\Gate\TenantIsolation\TenantRows;
use Erpify\Tests\Functional\Gate\TenantIsolation\TwoOrganizations;
use Erpify\Tests\Functional\ResolvesContainerServices;
use Erpify\Tests\Support\Dig;
use Erpify\Tests\Support\MercureClaims;
use Erpify\Tests\Support\RealtimeHub\HubServer;
use Erpify\Tests\Support\RealtimeHub\HubStreams;
use Override;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Mercure\Debug\TraceableHub;
use Symfony\Component\Mercure\HubRegistry;
use Symfony\Component\Mercure\Jwt\Grant;
use Symfony\Component\Mercure\Jwt\TokenFactoryInterface;

/**
 * Who receives what, asked of the hub: two organizations with a real sign-in, the cookie of the real authorize route, a
 * change made over HTTP, delivered by the real worker and read off real streams.
 *
 * Every case is one server, because booting it is the cost. A stream that must stay silent proves something only
 * while another shows the update went out, so each step waits for the one that has to receive it.
 *
 * @internal
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects") the server, its streams, its tokens and the two organizations
 */
#[CoversNothing]
final class RealtimeIsolationAtTheHubTest extends KernelTestCase
{
    use ResolvesContainerServices;

    private const string OLD_TOPIC = 'urn:erpify:backoffice:banks';

    private HubServer $server;

    private HubStreams $streams;

    private SeededOrganization $first;

    private SeededOrganization $second;

    #[Override]
    protected function setUp(): void
    {
        self::bootKernel();
        $container = self::getContainer();
        [$this->first, $this->second] = (new TwoOrganizations($container, new TenantRows($container)))->seed();
        $this->server = new HubServer($this->databaseUrl());
        $this->streams = new HubStreams($this->server->hub());
    }

    protected function tearDown(): void
    {
        $this->streams->close();
        $this->server->stop();
        (new TenantRows(self::getContainer()))->empty();
        parent::tearDown();
    }

    #[Test]
    public function aSubscriberReceivesWhatIsOfTheirOrganizationAndNothingElseHoweverTheyAsk(): void
    {
        [$ours, $topics, $cookie] = $this->signIn($this->first);
        [$theirs, $theirTopics, $theirCookie] = $this->signIn($this->second);
        $organization = \strtolower($this->first->id);

        $this->streams->open('ours', $topics, $cookie);
        $this->streams->open('theirs', $theirTopics, $theirCookie);
        $this->streams->open('everything', ['*'], $cookie);
        $this->streams->open('everything, expanded', ['{+any}'], $cookie);
        $this->streams->open('any organization', ['urn:erpify:org:{any}:backoffice:banks'], $cookie);
        $this->streams->open('both', [...$topics, ...$theirTopics], $cookie);
        $silent = [
            'the other organization' => $theirTopics,
            'the other organization, encoded twice' => \array_map(\rawurlencode(...), $theirTopics),
            'any organization, encoded twice' => ['urn:erpify:org:%7Bany%7D:backoffice:banks'],
            'ours in upper case' => \array_map(
                static fn (string $topic): string => \str_replace($organization, \strtoupper($organization), $topic),
                $topics,
            ),
            'topics with no organization' => [self::OLD_TOPIC, 'urn:erpify:backoffice:bank:{id}'],
        ];

        foreach ($silent as $name => $asked) {
            $this->streams->open($name, $asked, $cookie);
        }

        $this->streams->open('nobody asks for ours', $topics, null);
        $this->streams->open('nobody asks for everything', ['*'], null);
        $this->streams->open('no topic', [], $cookie);

        $statuses = $this->streams->statuses();
        $this->assertSame(400, $statuses['no topic'] ?? null);
        unset($statuses['no topic']);
        $this->assertSame([200], \array_values(\array_unique($statuses)));

        $this->rename($theirs, $this->second);
        $received = $this->types($this->streams->received('theirs', 1));
        $this->assertSame(['theirs' => ['bank.updated']], \array_filter($received));

        $this->rename($ours, $this->first);
        $received = $this->types($this->streams->received('ours', 1));
        $this->assertSame([
            'ours' => ['bank.updated'],
            'theirs' => ['bank.updated'],
            'everything' => ['bank.updated'],
            'everything, expanded' => ['bank.updated'],
            'any organization' => ['bank.updated'],
            'both' => ['bank.updated'],
        ], \array_filter($received));

        $this->aPreviousReleaseReachesNobody($cookie);
        $this->theHistoryIsReplayedToItsOwnOrganization($cookie, $theirCookie);
        $this->theApplicationPublishesOnlyInsideAnOrganization();
        $this->nobodyListsTheSubscriptions($cookie);
    }

    /** The worker of the release before publishes on topics with no organization, under a token that allows any. */
    private function aPreviousReleaseReachesNobody(string $cookie): void
    {
        $this->streams->open('a page of that release', [self::OLD_TOPIC], $cookie);
        $this->streams->open('its own cookie', [self::OLD_TOPIC], $this->token('subscribe', self::OLD_TOPIC));
        $this->streams->statuses();
        $before = $this->streams->received('ours', 1);

        $this->assertSame(200, $this->publish($this->token('publish', '*'), self::OLD_TOPIC));
        $after = $this->streams->received('its own cookie', 1);

        $this->assertSame(['{}'], $after['its own cookie'] ?? null);
        unset($before['its own cookie'], $after['its own cookie']);
        $this->assertSame($before, $after);
    }

    private function theHistoryIsReplayedToItsOwnOrganization(string $cookie, string $theirCookie): void
    {
        $this->streams->open('our history', ['*'], $cookie, 'earliest');
        $this->streams->open('their history', ['*'], $theirCookie, 'earliest');
        $this->streams->open('the history of nobody', ['*'], null, 'earliest');
        $this->streams->statuses();
        $this->streams->received('their history', 1);
        $received = $this->streams->received('our history', 1);

        $this->assertSame(Dig::array($received, 'ours'), Dig::array($received, 'our history'));
        $this->assertSame(Dig::array($received, 'theirs'), Dig::array($received, 'their history'));
        $this->assertSame([], Dig::array($received, 'the history of nobody'));
    }

    private function theApplicationPublishesOnlyInsideAnOrganization(): void
    {
        $hub = $this->service(HubRegistry::class)->getHub();
        $this->assertInstanceOf(TraceableHub::class, $hub);
        $own = $hub->getProvider()->getJwt();
        $this->assertSame([], MercureClaims::of($own)->subscribe);

        $inside = \sprintf('urn:erpify:org:%s:backoffice:banks', $this->first->id);
        $this->assertSame(200, $this->publish($own, $inside));
        $this->assertSame(403, $this->publish($own, self::OLD_TOPIC));
        $this->assertSame(403, $this->publish($own, '*'));
    }

    private function nobodyListsTheSubscriptions(string $cookie): void
    {
        [$status] = $this->send(\curl_init(), '/.well-known/mercure/subscriptions', headers: [
            'Cookie: mercureAuthorization=' . $cookie,
        ]);

        $this->assertSame(404, $status);
    }

    /**
     * @return array{CurlHandle, non-empty-list<string>, string} the browser, the bank topics it was told and its
     *                                                           cookie for the hub
     */
    private function signIn(SeededOrganization $organization): array
    {
        $browser = \curl_init();
        $this->assertInstanceOf(CurlHandle::class, $browser);
        [$status, $body] = $this->send($browser, '/api/v1/backoffice/login', sent: [
            'email' => $this->service(Connection::class)->fetchOne(
                'SELECT email FROM identity_user WHERE id = ?',
                [$organization->administratorId],
            ),
            'password' => TwoOrganizations::PASSWORD,
        ]);
        $this->assertSame(204, $status, $body);

        [$status, $body, $cookie] = $this->send($browser, '/api/v1/backoffice/banks/realtime/authorize');
        $this->assertSame(200, $status, $body);
        $answer = Dig::array(\json_decode($body, true, flags: JSON_THROW_ON_ERROR), 'data');
        $topics = \array_values(\array_filter($answer, \is_string(...)));
        $this->assertNotSame([], $topics);

        return [$browser, $topics, $cookie];
    }

    private function rename(CurlHandle $browser, SeededOrganization $organization): void
    {
        [$status, $body] = $this->send(
            $browser,
            '/api/v1/backoffice/banks/' . $organization->value('bank'),
            [
                'name' => 'Renamed ' . $organization->value('token'),
                'shortName' => $organization->value('bankShortName'),
            ],
            method: 'PUT',
        );
        $this->assertSame(200, $status, $body);
        $this->server->deliver(1);
    }

    private function publish(string $token, string $topic): int
    {
        $request = \curl_init($this->server->hub());
        $this->assertInstanceOf(CurlHandle::class, $request);
        \curl_setopt_array($request, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $token],
            CURLOPT_POSTFIELDS => \http_build_query(['topic' => $topic, 'data' => '{}', 'private' => 'on']),
        ]);
        \curl_exec($request);

        return \curl_getinfo($request, CURLINFO_RESPONSE_CODE);
    }

    /** A token as the hub would accept it from the release before, which this one no longer makes. */
    private function token(string $action, string $topic): string
    {
        $factory = $this->service(HubRegistry::class)->getHub()->getFactory();
        $this->assertInstanceOf(TokenFactoryInterface::class, $factory);

        return $factory->create([new Grant([$action], [$topic])]);
    }

    /**
     * @param array<string, list<string>> $received
     *
     * @return array<string, list<mixed>>
     */
    private function types(array $received): array
    {
        return \array_map(static fn (array $updates): array => \array_map(
            static fn (string $data): mixed => Dig::value(
                \json_decode($data, true, flags: JSON_THROW_ON_ERROR),
                'type',
            ),
            $updates,
        ), $received);
    }

    /**
     * @param array<string, mixed>|null $sent
     * @param list<string>              $headers
     * @param non-empty-string|null     $method
     *
     * @return array{int, string, string} the status, the body and the hub's cookie when the answer set one
     */
    private function send(
        CurlHandle|false $client,
        string $path,
        ?array $sent = null,
        array $headers = [],
        ?string $method = null,
    ): array {
        $this->assertInstanceOf(CurlHandle::class, $client);
        \curl_setopt_array($client, [
            CURLOPT_URL => $this->server->origin . $path,
            CURLOPT_COOKIEFILE => '',
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 30,
            CURLOPT_HTTPHEADER => [
                'Accept: application/json',
                'Content-Type: application/json',
                'Origin: ' . $this->server->origin,
                ...$headers,
            ],
            CURLOPT_HEADER => true,
        ]);
        null === $sent
            ? \curl_setopt($client, CURLOPT_HTTPGET, true)
            : \curl_setopt($client, CURLOPT_POSTFIELDS, \json_encode($sent, JSON_THROW_ON_ERROR));
        \curl_setopt($client, CURLOPT_CUSTOMREQUEST, $method);
        $answer = \curl_exec($client);
        $this->assertIsString($answer);
        [$headers, $body] = \explode("\r\n\r\n", $answer, 2) + ['', ''];
        \preg_match('/^set-cookie: mercureAuthorization=([^;\s]+)/im', $headers, $cookie);

        return [\curl_getinfo($client, CURLINFO_RESPONSE_CODE), $body, $cookie[1] ?? ''];
    }

    /** The database this suite is connected to, for a process whose configuration adds no suffix to its name. */
    private function databaseUrl(): string
    {
        $params = $this->service(Connection::class)->getParams();

        return \sprintf(
            'postgresql://%s:%s@%s:%d/%s?serverVersion=%s&charset=utf8',
            \rawurlencode($params['user'] ?? ''),
            \rawurlencode($params['password'] ?? ''),
            $params['host'] ?? '',
            $params['port'] ?? 5432,
            $params['dbname'] ?? '',
            $params['serverVersion'] ?? '',
        );
    }
}
