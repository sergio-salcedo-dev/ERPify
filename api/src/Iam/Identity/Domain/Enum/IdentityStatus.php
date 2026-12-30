<?php

declare(strict_types=1);

namespace Erpify\Iam\Identity\Domain\Enum;

/**
 * Lifecycle state of a {@see \Erpify\Iam\Identity\Domain\Entity\User} identity — the axis the admission
 * check reads between proving credentials and minting a session, where only `ACTIVE` is admitted.
 *
 * `INVITED` is an identity whose credential was never set (its `password_hash` stays null until it activates). Nothing
 * creates one: an invitation names an address, and the identity is created when it is accepted. `REVOKED` is an
 * `INVITED` one whose invitation was withdrawn. Neither belongs to any organization, and accepting an invitation
 * activates either.
 *
 * There is no state for somebody who was stopped: that is a suspension, which one organization decides and is kept on
 * their membership of it. An identity that was ever `ACTIVE` stays so until it is erased. There is deliberately no
 * `PENDING` either: a pending invitation is not a state of anybody's identity.
 *
 * The enum is pure vocabulary, mirroring {@see Role}: no method here ranks a state or encodes a transition.
 * The legal-transition machine lives on the {@see \Erpify\Iam\Identity\Domain\Entity\User} aggregate and the
 * admission policy in the Security user checker, so neither Domain vocabulary nor Application branches on a
 * raw case.
 */
enum IdentityStatus: string
{
    case INVITED = 'INVITED';
    case ACTIVE = 'ACTIVE';
    case REVOKED = 'REVOKED';
}
