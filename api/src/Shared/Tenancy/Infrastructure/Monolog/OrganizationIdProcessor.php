<?php

declare(strict_types=1);

namespace Erpify\Shared\Tenancy\Infrastructure\Monolog;

use Erpify\Shared\Tenancy\Infrastructure\ScopedTenantContext;
use Monolog\LogRecord;
use Monolog\Processor\ProcessorInterface;
use Override;

/**
 * Puts the organization of the unit of work in flight on every log record, under `extra.organization_id`, so an
 * incident can be bounded to a customer.
 *
 * Work that acts for no organization leaves the key out rather than writing an empty one: "no organization" and
 * "the field is broken" must not look alike.
 */
final readonly class OrganizationIdProcessor implements ProcessorInterface
{
    public const string EXTRA_KEY = 'organization_id';

    public function __construct(private ScopedTenantContext $tenant)
    {
    }

    #[Override]
    public function __invoke(LogRecord $record): LogRecord
    {
        $organizationId = $this->tenant->organizationIdIfAny();

        if (null !== $organizationId) {
            $record->extra[self::EXTRA_KEY] = $organizationId;
        }

        return $record;
    }
}
