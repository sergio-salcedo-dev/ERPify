<?php

declare(strict_types=1);

namespace Erpify\Iam\Identity\Application;

use Erpify\Iam\Session\Application\OrganizationsLastOpened;
use Erpify\Organization\Membership\Application\HeldMembership;
use Erpify\Organization\Membership\Application\PersonMemberships;
use Erpify\Shared\Uuid\Domain\InvalidUuidException;

/**
 * Which of their organizations somebody who has just proven who they are starts to work in.
 *
 * The one the browser was already working in, when the sign-in only renews that session; else the one they opened last;
 * else their oldest, and then it is a guess and they are asked, at every sign-in until they answer. Only where they may
 * work now counts. Somebody suspended everywhere is given one of them all the same, and it is the opening of the
 * session that refuses them.
 *
 * Ask it once every step of the sign-in has been passed, never before: where somebody works is told to nobody else.
 */
final readonly class ChooseSignInOrganization
{
    public function __construct(private PersonMemberships $memberships, private OrganizationsLastOpened $lastOpened)
    {
    }

    /**
     * @param string|null $current the organization of the session being renewed, if any
     *
     * @throws InvalidUuidException when the id is not a well-formed UUID
     *
     * @return SignInOrganization|null `null` when the person belongs to none
     */
    public function choose(string $userId, ?string $current): ?SignInOrganization
    {
        $held = $this->memberships->of($userId);
        $open = \array_values(\array_filter($held, static fn (HeldMembership $one): bool => $one->isActive()));

        if (\count($open) < 2) {
            $only = $open[0] ?? $held[0] ?? null;

            return $only instanceof HeldMembership ? new SignInOrganization($only->organizationId, false) : null;
        }

        $preferred = null === $current ? [] : [$current];

        if ([] === $this->among($open, $preferred)) {
            $preferred = $this->lastOpened->by($userId);
        }

        $known = $this->among($open, $preferred);

        return new SignInOrganization($known[0] ?? $open[0]->organizationId, [] === $known);
    }

    /**
     * @param list<HeldMembership> $open
     * @param list<string>         $organizationIds
     *
     * @return list<string> those of the ids that are open, in the order given
     */
    private function among(array $open, array $organizationIds): array
    {
        return \array_values(\array_filter(
            $organizationIds,
            static fn (string $id): bool => \array_any($open, static fn (HeldMembership $one): bool => $one->isOf($id)),
        ));
    }
}
