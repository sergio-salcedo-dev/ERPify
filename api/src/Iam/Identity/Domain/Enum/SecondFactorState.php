<?php

declare(strict_types=1);

namespace Erpify\Iam\Identity\Domain\Enum;

/**
 * Where an identity's second factor stands, as an administrator needs to know it before resetting one: none that
 * gates anything (no factor, or a pending enrolment, which gates nothing and closes by itself), an enabled factor,
 * or an enabled factor whose second step is hard-locked after repeated wrong codes — the one state in which a reset
 * asks for an explicit confirmation, because whoever entered those codes knew the password.
 */
enum SecondFactorState: string
{
    case NotEnabled = 'not-enabled';
    case Enabled = 'enabled';
    case Locked = 'locked';
}
