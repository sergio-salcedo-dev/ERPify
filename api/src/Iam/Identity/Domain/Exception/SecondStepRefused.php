<?php

declare(strict_types=1);

namespace Erpify\Iam\Identity\Domain\Exception;

use Erpify\Shared\ErrorContract\Domain\Exception\DomainException;
use Erpify\Shared\ErrorContract\Domain\Exception\Unauthenticated;
use Erpify\Shared\Persistence\Domain\CommittedRefusal;

/**
 * A pre-session flow's second step refused the code it was handed — wrong, outside the window, malformed, already
 * accepted once, or presented to a factor whose second step is locked — or the identity vanished between its
 * credential and its code. One answer for every kind, and it is the sign-in's own uniform failure: the
 * {@see Unauthenticated} marker, 401 `unauthenticated` and the very title a wrong password draws, so a refused code
 * is indistinguishable on the wire from a credential that never matched.
 *
 * A domain exception rather than a Symfony authentication exception, because it is raised from a login-success
 * listener: an authentication exception there would be taken by the firewall's own exception listener instead of
 * the RFC 9457 pipeline.
 *
 * A {@see CommittedRefusal}: the refusal was counted against the factor, and that count and its audit row are
 * committed before the refusal propagates, or the lock they bound would never be reached. It carries no context.
 */
final class SecondStepRefused extends DomainException implements Unauthenticated, CommittedRefusal
{
    public const string TYPE = 'unauthenticated';

    public function __construct()
    {
        parent::__construct(type: self::TYPE, title: 'Invalid credentials.');
    }
}
