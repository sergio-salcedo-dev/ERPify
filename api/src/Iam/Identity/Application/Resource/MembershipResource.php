<?php

declare(strict_types=1);

namespace Erpify\Iam\Identity\Application\Resource;

/**
 * An organization the person signed in may work in, as they choose it. The id is the membership's, which is what a
 * switch is asked with; the organization's own is not on the wire.
 */
final readonly class MembershipResource
{
    /**
     * @param bool $active whether it is the one the current session acts for
     */
    public function __construct(
        public string $id,
        public string $organizationName,
        public bool $active,
    ) {
    }
}
