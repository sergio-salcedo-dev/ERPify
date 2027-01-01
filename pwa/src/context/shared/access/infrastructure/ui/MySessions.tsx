"use client";

import { useRef } from "react";
import { useTranslations } from "next-intl";
import { AsyncBoundary, MutationError, StatusBadge } from "@/components/erpify";
import { announce } from "@/components/erpify/liveAnnouncer";
import { Button } from "@/components/ui/button";
import { useDateTimeProvider } from "@/context/shared/date-time-provider/infrastructure/useDateTimeProvider";
import { isOutcomeUnknown } from "@/context/shared/http-client/domain/isOutcomeUnknown";
import { ViewStatus } from "@/context/shared/view-state/domain/ViewState";
import { useMySessions } from "../../application/useMySessions";
import type { SessionSummary } from "../../domain/SessionSummary";

/**
 * The signed-in user's active sessions. The current session is labelled "This
 * device" textually (not by colour alone); the only revoke affordance is the
 * bulk "Sign out other devices", which never closes the current session. After a
 * successful revoke the list simply refreshes — a calm signal, no toast — and a screen reader, which the shorter
 * list tells nothing, is told in words.
 */
export function MySessions() {
  const {
    state,
    sessions,
    problem,
    hasOtherSessions,
    revoking,
    revokeProblem,
    revokeOthers,
    dismissRevokeProblem,
    reload,
  } = useMySessions();
  // The retry leaves with the error and the sign-out is disabled while it runs, so a focus on either
  // moves to the section first.
  const sectionRef = useRef<HTMLElement>(null);
  const t = useTranslations("profile");

  const unknownWords = {
    title: t("sessions.unknown"),
    detail: state === ViewStatus.ERROR ? t("sessions.unknownUnread") : t("sessions.unknownDetail"),
  };

  const signOutOthers = async (): Promise<void> => {
    sectionRef.current?.focus();
    if (await revokeOthers()) announce(t("sessions.revoked"));
  };

  return (
    <section
      ref={sectionRef}
      tabIndex={-1}
      className="my-sessions space-y-4 outline-none"
      data-testid="my-sessions"
      aria-labelledby="my-sessions__title"
      aria-busy={revoking}
    >
      <div className="my-sessions__header flex flex-wrap items-center justify-between gap-3">
        <h2
          id="my-sessions__title"
          className="my-sessions__title text-foreground text-lg font-semibold"
        >
          {t("sessions.active")}
        </h2>
        <Button
          type="button"
          variant="outline"
          size="sm"
          disabled={!hasOtherSessions || revoking}
          onClick={signOutOthers}
          title={t("sessions.revokeHint")}
          aria-label={t("sessions.revoke")}
          data-testid="my-sessions__revoke-others"
        >
          {t("sessions.revoke")}
        </Button>
      </div>

      {revokeProblem ? (
        <MutationError
          problem={revokeProblem}
          words={isOutcomeUnknown(revokeProblem) ? unknownWords : undefined}
          onDismiss={dismissRevokeProblem}
          testId="my-sessions__revoke-error"
        />
      ) : null}

      <AsyncBoundary
        state={state}
        data={sessions}
        error={problem ?? undefined}
        errorAction={
          <Button
            type="button"
            variant="outline"
            size="sm"
            onClick={() => {
              sectionRef.current?.focus();
              reload();
            }}
            title={t("sessions.retryHint")}
            aria-label={t("sessions.retry")}
            data-testid="my-sessions__retry"
          >
            {t("sessions.retry")}
          </Button>
        }
        emptyHeading={t("sessions.empty")}
        emptyDescription={t("sessions.emptyHint")}
      >
        {(rows) => (
          <ul className="my-sessions__list space-y-2" data-testid="my-sessions__list">
            {rows.map((session) => (
              <SessionRow key={session.id} session={session} />
            ))}
          </ul>
        )}
      </AsyncBoundary>
    </section>
  );
}

function SessionRow({ session }: Readonly<{ session: SessionSummary }>) {
  const t = useTranslations("profile");
  const dates = useDateTimeProvider();
  return (
    <li
      className="my-sessions__row border-border flex items-center justify-between gap-3 rounded-md border p-3"
      data-testid={`my-sessions__row-${session.id}`}
    >
      <div className="my-sessions__row-info min-w-0 space-y-0.5">
        <p className="my-sessions__device text-foreground text-sm font-medium wrap-anywhere">
          {session.device}
        </p>
        <p
          className="my-sessions__created text-muted-foreground text-xs"
          title={dates.formatIsoToLocalDateTime(session.createdAt)}
        >
          {t("sessions.signedIn", { when: dates.formatIsoToRelative(session.createdAt) })}
        </p>
      </div>
      {session.current ? (
        <StatusBadge
          variant="success"
          label={t("sessions.current")}
          testId={`my-sessions__current-${session.id}`}
        />
      ) : null}
    </li>
  );
}
