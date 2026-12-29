<?php

declare(strict_types=1);

namespace Erpify\Shared\Realtime\Infrastructure;

use Erpify\Shared\Realtime\Application\RealtimePublisher;
use Erpify\Shared\Realtime\Domain\RealtimeTopic;
use JsonException;
use LogicException;
use Override;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;
use Symfony\Component\Mercure\HubInterface;
use Symfony\Component\Mercure\Update;

/** Every update is private: the hub hands a public one to anybody, a client with no cookie included. */
#[AsAlias(RealtimePublisher::class)]
final readonly class MercureRealtimePublisher implements RealtimePublisher
{
    public function __construct(private HubInterface $hub)
    {
    }

    /**
     * @param RealtimeTopic[] $topics
     *
     * @throws JsonException
     */
    #[Override]
    public function publish(string $organizationId, array $topics, array $payload): void
    {
        $this->hub->publish(new Update(
            \array_map(
                static fn (RealtimeTopic $topic): string => $topic->isTemplate()
                    ? throw new LogicException('A realtime message is about a record or a collection, not a template.')
                    : $topic->inOrganization($organizationId),
                $topics,
            ),
            \json_encode($payload, JSON_THROW_ON_ERROR),
            true,
        ));
    }
}
