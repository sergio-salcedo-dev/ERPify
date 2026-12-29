import type { Identity, Membership } from "@/context/shared/access/domain/Identity";
import type { Session } from "@/context/shared/access/domain/Session";
import { SIGNED_IN_SESSION } from "./(auth)/_session";

function id(n: number): string {
  return `0190a001-0000-7000-8000-${String(n).padStart(12, "0")}`;
}

/** A person of these organizations, working in the first unless told otherwise. */
export function memberOf(names: readonly string[], activeIndex = 0): Membership[] {
  return names.map((organizationName, index) => ({
    id: id(index + 1),
    organizationName,
    active: index === activeIndex,
  }));
}

export function sessionIn(memberships: Membership[], rest: Partial<Identity> = {}): Session {
  return { ...SIGNED_IN_SESSION, user: { ...SIGNED_IN_SESSION.user, memberships, ...rest } };
}
