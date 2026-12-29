"use client";

import { useEffect, type ReactNode } from "react";
import { useRouter } from "next/navigation";
import { useSession } from "../../application/useSession";
import { AuthStatus } from "./AuthContext";
import { SignInReason } from "../../domain/SignInReason";
import { isReplacementUnconfirmed } from "@/context/shared/navigation/infrastructure/credentialReplacement";
import { pathForMovedSession } from "@/context/shared/navigation/infrastructure/movedSession";
import { Routes } from "@/context/shared/routing/domain/Routes";
import { safeInternalPath } from "@/context/shared/navigation/domain/safeInternalPath";
import { useDeparture } from "@/context/shared/navigation/application/useDeparture";

/**
 * Route protection. Identity is resolved before authorization: while the
 * provider is `hydrating` it renders nothing and does not redirect (the stored
 * session has not been read yet). Once resolved, only an `authenticated` (ACTIVE)
 * session sees the children. `unavailable` (the server answered 502/503/504: it
 * cannot tell whether anyone is signed in) is replaced by /maintenance, since
 * /login would be refused by the same outage; anything else is redirected to
 * /login. Both carry the blocked target in `?next=`, so sign-in can return there
 * and the maintenance page's retry can go back to it.
 * Protected content therefore never flashes on the strength of a default session.
 */
export function RequireAuth({ children }: Readonly<{ children: ReactNode }>) {
  const router = useRouter();
  const { status } = useSession();
  const departing = useDeparture() !== null;

  useEffect(() => {
    if (status !== AuthStatus.UNAUTHENTICATED && status !== AuthStatus.UNAVAILABLE) return;
    // A full-document departure already owns a navigation away from here; redirecting on top
    // of it would race two navigations against the same document. Whoever claimed it releases
    // once its own outcome is known, which re-runs this effect.
    //
    // The claim rather than a boolean on this context: the third reader of this same fact is
    // `FetchHttpClient`, a module-level function inside an infrastructure adapter that reaches
    // no provider, so a context value could never have served it. Reading the claim here is
    // what keeps the fact single-owned instead of mirrored in two places that must agree.
    if (departing) return;
    // Read the live location inside the effect (client-only) so the deep link is
    // preserved without pulling useSearchParams + a Suspense boundary into the
    // guard. safeInternalPath keeps a tampered target from becoming an open
    // redirect even though this one originates from our own routing.
    const isUnconfirmed = isReplacementUnconfirmed();
    // Nobody confirmed a change of organization, so the next session may be in the other one.
    const target = safeInternalPath(
      isUnconfirmed
        ? pathForMovedSession()
        : `${globalThis.location.pathname}${globalThis.location.search}`,
      Routes.BACKOFFICE,
    );
    const destination = status === AuthStatus.UNAVAILABLE ? Routes.MAINTENANCE : Routes.LOGIN;
    const why =
      status === AuthStatus.UNAUTHENTICATED && isUnconfirmed
        ? `&reason=${SignInReason.ACCESS_UNCONFIRMED}`
        : "";
    router.replace(`${destination}?next=${encodeURIComponent(target)}${why}`);
  }, [status, departing, router]);

  if (status !== AuthStatus.AUTHENTICATED) return null;
  return <>{children}</>;
}
