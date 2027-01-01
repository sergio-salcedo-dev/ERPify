"use client";

import { UserStatus } from "@/context/shared/access/domain/UserStatus";
import { useRef, useState, type ReactNode } from "react";
import Link from "next/link";
import { useParams } from "next/navigation";
import { useTranslations } from "next-intl";
import { ChevronLeft, Clock, RefreshCw } from "lucide-react";
import type { User } from "@/context/backoffice/user/domain/User";
import type { UserInput } from "@/context/backoffice/user/domain/UserRepository";
import { useFocusFallback } from "@/context/shared/keyboard/application/useFocusFallback";
import { useResourceItem } from "@/context/shared/resource/application/useResourceItem";
import { CopyButton, EmptyState, ProblemDisplay } from "@/components/erpify";
import type { ProblemDetails } from "@/context/shared/error/domain/ProblemDetails";
import { HttpStatus } from "@/context/shared/http-client/domain/HttpStatus";
import { buttonVariants } from "@/components/ui/button-variants";
import { cn } from "@/components/cn";
import { useDateTimeProvider } from "@/context/shared/date-time-provider/infrastructure/useDateTimeProvider";
import { ViewStatus } from "@/context/shared/view-state/domain/ViewState";
import { useSession } from "@/context/shared/access/application/useSession";
import { AvatarControl } from "@/app/backoffice/_components/AvatarControl";
import { UserAvatar } from "@/app/backoffice/_components/UserAvatar";
import { useOwnAvatarSessionSync } from "@/app/backoffice/_lib/useOwnAvatarSessionSync";
import { userRoutes } from "../_lib/userRoutes";
import { isOwnIdentity } from "../_lib/isOwnIdentity";
import { UserStatusBadge } from "./UserStatusBadge";
import { RolesBadges } from "./RolesBadges";
import { UserStatusControl } from "./UserStatusControl";
import { UserRolesControl } from "./UserRolesControl";
import { UserEraseControl } from "./UserEraseControl";
import { UserRemoveControl } from "./UserRemoveControl";
import { UserSecondFactorControl } from "./UserSecondFactorControl";

/**
 * Owns the single-user read path. Mounted only by the `users.read` gate, so its
 * hooks — and the request they issue — never run for a session without the
 * permission, which keeps false `ACCESS_DENIED` rows out of the audit trail.
 * The gate suppresses the request; it does not authorize. `users.read` is
 * enforced by the API on the endpoint, and that remains the only control.
 */
export function UserDetailView() {
  const t = useTranslations("users");
  const dates = useDateTimeProvider();
  const params = useParams<{ id: string }>();
  const id = params?.id ?? "";
  const { session } = useSession();
  const syncOwnAvatar = useOwnAvatarSessionSync();
  const {
    item: user,
    state,
    problem,
    isStale,
    isReading,
    reload,
  } = useResourceItem<User, UserInput>("BackOfficeUserRepository", id);
  const viewRef = useRef<HTMLDivElement>(null);
  const focusFallback = useFocusFallback(viewRef, isReading);
  // Erased or removed: nothing more can be done to them, although this stays until the list arrives.
  const [goneId, setGoneId] = useState<string | null>(null);

  const readAgain = (): void => {
    focusFallback.hold();
    reload();
  };

  // Only a 404 means the identity is gone. Any other failure — a transport blip after a successful
  // mutation, a 500, a revoked permission — must not be reported as a deletion the operator did not cause.
  const isMissing = state === ViewStatus.ERROR && problem?.status === HttpStatus.NOT_FOUND;
  const hasFailed = state === ViewStatus.ERROR && !isMissing;

  const retryAction = <RetryAction isReading={isReading} onRetry={readAgain} />;

  return (
    <div
      ref={viewRef}
      tabIndex={-1}
      className="users-detail mx-auto w-full max-w-screen-2xl space-y-4 outline-none sm:space-y-6"
      data-testid="users-detail"
      data-state={state}
    >
      <Link
        href={userRoutes.list}
        className="text-muted-foreground hover:text-foreground inline-flex items-center gap-1 any-pointer-coarse:min-h-11 text-xs"
        aria-label={t("back")}
        title={t("back")}
        data-testid="users-detail__back-link"
      >
        <ChevronLeft className="size-3" aria-hidden="true" />
        {t("back")}
      </Link>

      {state === ViewStatus.LOADING ? (
        <output className="text-muted-foreground block text-sm" data-testid="users-detail__loading">
          {t("detail.loading")}
        </output>
      ) : null}

      {isMissing ? (
        <div data-testid="users-detail__not-found">
          <EmptyState
            variant="first-run"
            heading={t("detail.missing")}
            description={t("detail.missingHint")}
            action={
              <Link
                href={userRoutes.list}
                className={cn(buttonVariants())}
                data-testid="users-detail__back-to-list"
              >
                {t("back")}
              </Link>
            }
          />
        </div>
      ) : null}

      {hasFailed ? (
        <div data-testid="users-detail__error">
          <ReadFailure problem={problem} action={retryAction} />
        </div>
      ) : null}

      {state === ViewStatus.READY && user ? (
        <>
          {isStale ? <StaleNotice problem={problem} action={retryAction} /> : null}

          <header
            className="users-detail__header flex flex-col gap-3 sm:flex-row sm:items-start sm:justify-between"
            data-testid="users-detail__header"
          >
            <div className="flex min-w-0 items-start gap-3">
              {isOwnIdentity(session, user.id) ? null : (
                <UserAvatar
                  user={user}
                  className="size-14 rounded-lg"
                  testId="users-detail__avatar"
                />
              )}
              <div className="min-w-0">
                <h1
                  className="text-foreground min-w-0 text-xl font-semibold tracking-tight break-words sm:text-2xl"
                  data-testid="users-detail__email"
                >
                  {user.email}
                </h1>
                <div className="mt-1 flex min-w-0 items-center gap-2">
                  <UserStatusBadge status={user.status} testId="users-detail__status-badge" />
                </div>
              </div>
            </div>
          </header>

          {isOwnIdentity(session, user.id) ? (
            <section className="users-detail__avatar space-y-2">
              <h2 className="text-foreground text-sm font-semibold">{t("detail.avatar")}</h2>
              <AvatarControl
                key={user.id}
                userId={user.id}
                email={user.email}
                hasAvatar={user.hasAvatar}
                onHoldsChange={syncOwnAvatar}
                testIdPrefix="users-detail__avatar-field"
              />
            </section>
          ) : null}

          <dl
            className="users-detail__meta border-border bg-card grid grid-cols-1 gap-4 rounded-lg border p-4 sm:grid-cols-2"
            data-testid="users-detail__meta"
          >
            <Field label={t("field.email")} value={user.email} testId="users-detail__field-email" />
            <div className="users-detail__field">
              <dt className="text-muted-foreground text-xs font-medium tracking-wide uppercase">
                {t("field.status")}
              </dt>
              <dd className="mt-1">
                <UserStatusBadge status={user.status} testId="users-detail__field-status" />
              </dd>
            </div>
            <div className="users-detail__field sm:col-span-2">
              <dt className="text-muted-foreground text-xs font-medium tracking-wide uppercase">
                {t("field.roles")}
              </dt>
              <dd className="mt-1">
                <RolesBadges roles={user.roles} testId="users-detail__field-roles" />
              </dd>
            </div>
            <Field
              label={t("field.created")}
              value={dates.formatIsoToRelative(user.createdAt)}
              valueTitle={dates.formatIsoToLocalDateTime(user.createdAt)}
              icon={<Clock className="size-3.5" aria-hidden="true" />}
              testId="users-detail__field-created"
            />
            <Field
              label={t("field.updated")}
              value={dates.formatIsoToRelative(user.updatedAt)}
              valueTitle={dates.formatIsoToLocalDateTime(user.updatedAt)}
              icon={<RefreshCw className="size-3.5" aria-hidden="true" />}
              testId="users-detail__field-updated"
            />
            <div className="users-detail__field sm:col-span-2">
              <dt className="text-muted-foreground text-xs font-medium tracking-wide uppercase">
                {t("field.identifier")}
              </dt>
              <dd className="mt-1 flex items-center gap-2">
                <span
                  className="users-detail__id text-foreground min-w-0 truncate font-mono text-xs"
                  data-testid="users-detail__id"
                >
                  {user.id}
                </span>
                <CopyButton
                  value={user.id}
                  iconOnly
                  size="icon-sm"
                  label={t("copyId.label")}
                  copiedLabel={t("copyId.copied")}
                  errorLabel={t("copyId.failed")}
                  title={t("copyId.hint", { id: user.id })}
                  testId="users-detail__id-copy"
                />
              </dd>
            </div>
          </dl>

          <fieldset disabled={goneId === user.id} className="min-w-0 space-y-4 sm:space-y-6">
            {user.status === UserStatus.INVITED ? (
              <p className="text-muted-foreground text-sm" data-testid="users-detail__pending">
                {t("detail.pending")}
              </p>
            ) : (
              <>
                <UserRolesControl user={user} onChanged={readAgain} onReload={readAgain} />

                <UserStatusControl user={user} onChanged={readAgain} onReload={readAgain} />

                <UserSecondFactorControl user={user} onChanged={readAgain} />
              </>
            )}

            <UserRemoveControl user={user} onDone={() => setGoneId(user.id)} />

            <UserEraseControl user={user} onDone={() => setGoneId(user.id)} />
          </fieldset>
        </>
      ) : null}
    </div>
  );
}

/** It stays while it asks again, so the focus is not dropped. */
function RetryAction({
  isReading,
  onRetry,
}: Readonly<{ isReading: boolean; onRetry: () => void }>) {
  const t = useTranslations("users");
  return (
    <button
      type="button"
      onClick={() => {
        if (!isReading) onRetry();
      }}
      aria-disabled={isReading}
      className={cn(buttonVariants(), "aria-disabled:opacity-50")}
      title={t("detail.retryHint")}
      aria-label={t("list.retry")}
      data-testid="users-detail__retry"
    >
      <RefreshCw className={cn("size-4", isReading && "animate-spin")} aria-hidden="true" />
      {t("list.retry")}
    </button>
  );
}

/** What is on screen is the last read that arrived; why the next one did not is the server's to say. */
function StaleNotice({
  problem,
  action,
}: Readonly<{ problem: ProblemDetails | null; action: ReactNode }>) {
  const t = useTranslations("users");
  const title = t("detail.stale");
  return (
    <div className="users-detail__stale" data-testid="users-detail__stale">
      {problem ? (
        <ProblemDisplay
          problem={problem}
          // The title gives way to the headline, so a problem that says no more than its title says it below.
          words={{ title, detail: problem.detail ? undefined : problem.title }}
          action={action}
        />
      ) : (
        <div
          role="alert"
          className="border-warning/40 bg-warning/10 flex flex-wrap items-center justify-between gap-3 rounded-md border p-3"
        >
          <p className="text-foreground min-w-0 flex-1 text-sm">{title}</p>
          {action}
        </div>
      )}
    </div>
  );
}

function ReadFailure({
  problem,
  action,
}: Readonly<{ problem: ProblemDetails | null; action: ReactNode }>) {
  const t = useTranslations("users");
  if (problem) return <ProblemDisplay problem={problem} action={action} />;
  return (
    <EmptyState
      variant="first-run"
      heading={t("detail.failed")}
      description={t("detail.failedHint")}
      action={action}
    />
  );
}

function Field({
  label,
  value,
  valueClassName,
  valueTitle,
  icon,
  testId,
}: Readonly<{
  label: string;
  value: string;
  valueClassName?: string;
  valueTitle?: string;
  icon?: ReactNode;
  testId?: string;
}>) {
  return (
    <div className="users-detail__field">
      <dt className="text-muted-foreground flex items-center gap-1.5 text-xs font-medium tracking-wide uppercase">
        {icon}
        {label}
      </dt>
      <dd
        className={cn("text-foreground mt-1 text-sm break-words", valueClassName)}
        title={valueTitle}
        data-testid={testId}
      >
        {value}
      </dd>
    </div>
  );
}
