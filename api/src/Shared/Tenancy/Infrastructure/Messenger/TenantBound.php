<?php

declare(strict_types=1);

namespace Erpify\Shared\Tenancy\Infrastructure\Messenger;

use Attribute;

/**
 * Declares that a message handler acts for one organization, so a delivery that names none must not reach it.
 * {@see RefuseTenantlessDeliveryMiddleware} enforces it; a handler without it is a platform handler and works
 * on rows that carry their own organization.
 */
#[Attribute(Attribute::TARGET_CLASS)]
final readonly class TenantBound
{
}
