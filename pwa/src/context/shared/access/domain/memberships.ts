import type { Identity, Membership } from "./Identity";

/** The one this session acts for, or `undefined` when the server did not say. */
export function activeMembership(identity: Identity): Membership | undefined {
  return identity.memberships?.find((membership) => membership.active);
}

export function hasSeveralOrganizations(identity: Identity): boolean {
  return (identity.memberships?.length ?? 0) > 1;
}

/** Whether the person has yet to say where they want to work. With fewer than two there is nothing to ask. */
export function owesOrganizationChoice(identity: Identity): boolean {
  return identity.chooseOrganization === true && hasSeveralOrganizations(identity);
}

/**
 * Whether `now` is somebody else, or the same person in another organization, than `then`. What a page shows belongs to
 * the first, so it cannot go on as the second.
 */
export function worksElsewhere(then: Identity, now: Identity): boolean {
  if (then.id !== now.id) return true;
  const before = activeMembership(then);
  const after = activeMembership(now);
  return before !== undefined && after !== undefined && before.id !== after.id;
}
