<?php

declare(strict_types=1);

namespace Erpify\Organization\Membership\Domain\Exception;

use Erpify\Shared\ErrorContract\Domain\Exception\DomainException;
use Erpify\Shared\ErrorContract\Domain\Exception\NotFound;

/**
 * The person signed in cannot work under that membership. One answer for one that does not exist, one that is somebody
 * else's and one that is suspended: telling them apart would say which ids are real.
 */
final class MembershipNotFound extends DomainException implements NotFound
{
    public function __construct()
    {
        parent::__construct(
            type: 'membership-not-found',
            title: 'You cannot work in that organization.',
        );
    }
}
