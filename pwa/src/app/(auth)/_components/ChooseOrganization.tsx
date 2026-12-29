"use client";

import { useCallback, useEffect, useState } from "react";
import { useRouter, useSearchParams } from "next/navigation";
import { useTranslations } from "next-intl";
import { Button } from "@/components/ui/button";
import {
  SwitchPhase,
  useOrganizationSwitch,
} from "@/context/shared/access/application/useOrganizationSwitch";
import { NotSignedOut, whyNotSignedOut } from "@/context/shared/access/application/whyNotSignedOut";
import { signOutInTime } from "@/context/shared/access/application/signOutInTime";
import { useSession } from "@/context/shared/access/application/useSession";
import { owesOrganizationChoice } from "@/context/shared/access/domain/memberships";
import {
  OrganizationList,
  OrganizationSwitchError,
  RequireAuth,
} from "@/context/shared/access/infrastructure/ui";
import { isInBackOffice } from "@/context/shared/navigation/domain/backOfficePath";
import { safeInternalPathname } from "@/context/shared/navigation/domain/safeInternalPath";
import { beginSignOutDeparture } from "@/context/shared/navigation/infrastructure/signOutDeparture";
import { Routes } from "@/context/shared/routing/domain/Routes";

/**
 * Where to go on from here: the back-office page that was asked for, by its path alone. Its query stays behind, because
 * a cursor or a filter may name a record of another organization.
 */
function backOfficePath(next: string | null): string {
  const pathname = safeInternalPathname(next, Routes.BACKOFFICE);
  return isInBackOffice(pathname) ? pathname : Routes.BACKOFFICE;
}

/** Asks somebody of several organizations where they want to work, before anything of any of them is shown. */
export function ChooseOrganization() {
  return (
    <RequireAuth>
      <Question />
    </RequireAuth>
  );
}

function Question() {
  const t = useTranslations("auth.chooseOrganization");
  const switching = useTranslations("shell.organization");
  const signingOut = useTranslations("shell.signOut");
  const router = useRouter();
  const destination = backOfficePath(useSearchParams().get("next"));
  const { session, logout } = useSession();
  const { phase, target, problem, switchTo, load, dismissProblem } =
    useOrganizationSwitch(destination);
  // What the sign-out is doing, as the status says it, or `null` while none is under way.
  const [leaving, setLeaving] = useState<string | null>(null);
  const [notSignedOut, setNotSignedOut] = useState<NotSignedOut | null>(null);
  const owed = session !== null && owesOrganizationChoice(session.user);

  // Stable, so React calls it once per heading: it takes the focus when it appears, and never again.
  const focusHeading = useCallback((heading: HTMLHeadingElement | null) => heading?.focus(), []);

  useEffect(() => {
    if (session !== null && !owed) router.replace(destination);
  }, [session, owed, destination, router]);

  if (!owed) return null;

  if (phase === SwitchPhase.STALLED && target) {
    return (
      <div key="stalled" className="space-y-4" data-testid="choose-organization__stalled">
        <h1
          ref={focusHeading}
          tabIndex={-1}
          className="text-foreground text-xl font-semibold break-words outline-none"
        >
          {switching("stalled.title", { name: target.organizationName })}
        </h1>
        <p className="text-muted-foreground text-sm">{switching("stalled.body")}</p>
        <Button type="button" className="w-full" onClick={load}>
          {switching("stalled.load")}
        </Button>
      </div>
    );
  }

  const whyStillSignedIn: Record<NotSignedOut, string> = {
    [NotSignedOut.UNCONFIRMED]: signingOut("unconfirmed"),
    [NotSignedOut.BUSY]: signingOut("busy"),
    [NotSignedOut.NOT_BY_THE_SERVER]: signingOut("notByTheServer"),
    [NotSignedOut.CODES_UNREAD]: signingOut("codesUnread"),
  };
  const isOutOfReach = leaving !== null || phase !== SwitchPhase.IDLE;

  const signOut = async (): Promise<void> => {
    if (isOutOfReach) return;
    setLeaving(signingOut("leaving"));
    setNotSignedOut(null);
    const departure = beginSignOutDeparture();
    try {
      await signOutInTime(logout, () => setLeaving(signingOut("waiting")));
    } catch (error) {
      departure.stay();
      setLeaving(null);
      setNotSignedOut(whyNotSignedOut(error));
      return;
    }
    departure.leave(Routes.HOME, () => setLeaving(null));
  };

  return (
    <div key="question" className="space-y-4" data-testid="choose-organization">
      <div className="space-y-1">
        <h1
          ref={focusHeading}
          tabIndex={-1}
          className="text-foreground text-xl font-semibold outline-none"
        >
          {t("title")}
        </h1>
        <p className="text-muted-foreground text-sm">{t("purpose")}</p>
        {destination === Routes.BACKOFFICE ? null : (
          <p className="text-muted-foreground text-sm">{t("destination")}</p>
        )}
      </div>
      {problem ? (
        <OrganizationSwitchError
          problem={problem}
          onDismiss={dismissProblem}
          testId="choose-organization__error"
        />
      ) : null}
      <OrganizationList
        memberships={session.user.memberships ?? []}
        marksCurrent={false}
        opening={target}
        busyWith={leaving}
        onChoose={(membership) => {
          setNotSignedOut(null);
          void switchTo(membership);
        }}
      />
      <Button
        type="button"
        variant="ghost"
        className="w-full aria-disabled:cursor-not-allowed aria-disabled:opacity-60"
        aria-disabled={isOutOfReach}
        onClick={() => void signOut()}
        data-testid="choose-organization__sign-out"
      >
        {t("signOut")}
      </Button>
      {notSignedOut ? (
        <p
          role="alert"
          className="text-destructive text-sm"
          data-testid="choose-organization__not-signed-out"
        >
          {whyStillSignedIn[notSignedOut]}
        </p>
      ) : null}
    </div>
  );
}
