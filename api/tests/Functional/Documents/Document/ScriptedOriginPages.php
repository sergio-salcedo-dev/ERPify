<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Documents\Document;

use Erpify\Shared\Images\Domain\ImageId;
use Erpify\Shared\Images\Domain\OwnedOrigin;
use Erpify\Shared\Images\Domain\Repository\ImagesOfEveryOrganization;
use Erpify\Tests\Double\Tenancy\FixedTenantContext;
use LogicException;
use Override;
use Throwable;

/**
 * Hands the orphan sweep the pages of origins it is given, one per call, or throws the one that is a failure.
 *
 * @internal
 */
final class ScriptedOriginPages implements ImagesOfEveryOrganization
{
    /**
     * @param list<list<string>|Throwable> $pages
     */
    public function __construct(private array $pages)
    {
    }

    #[Override]
    public function belongsToAnotherThan(string $organizationId, ImageId $id): bool
    {
        throw new LogicException('The sweep releases by origin and never asks whose one image is.');
    }

    #[Override]
    public function remove(ImageId $id): void
    {
        throw new LogicException('The sweep queues a release and removes no row.');
    }

    #[Override]
    public function originsOfType(string $type, int $limit, ?OwnedOrigin $after = null): array
    {
        $page = \array_shift($this->pages) ?? [];

        if ($page instanceof Throwable) {
            throw $page;
        }

        return \array_map(
            static fn (string $id): OwnedOrigin => new OwnedOrigin(FixedTenantContext::ORGANIZATION_ID, $id),
            $page,
        );
    }
}
