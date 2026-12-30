"use client";

import { useEffect, type ReactNode } from "react";
import { usePathname, useRouter } from "next/navigation";
import { useSession } from "@/context/shared/access/application/useSession";
import { owesOrganizationChoice } from "@/context/shared/access/domain/memberships";
import { Routes } from "@/context/shared/routing/domain/Routes";

/**
 * Nothing of the back office is drawn, nor asked for, until somebody of several organizations has said where they want
 * to work: the session is in one of them only for want of an answer.
 */
export function OrganizationChoiceGate({ children }: Readonly<{ children: ReactNode }>) {
  const router = useRouter();
  const pathname = usePathname();
  const { session } = useSession();
  const owed = session !== null && owesOrganizationChoice(session.user);

  useEffect(() => {
    if (!owed) return;
    router.replace(`${Routes.CHOOSE_ORGANIZATION}?next=${encodeURIComponent(pathname)}`);
  }, [owed, pathname, router]);

  return owed ? null : <>{children}</>;
}
