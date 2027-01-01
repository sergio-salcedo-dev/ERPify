"use client";

import { useRef } from "react";
import { useTranslations } from "next-intl";
import { AsyncBoundary, CopyButton } from "@/components/erpify";
import { Button } from "@/components/ui/button";
import { useDateTimeProvider } from "@/context/shared/date-time-provider/infrastructure/useDateTimeProvider";
import type { OrganizationProfileState } from "@/context/backoffice/organization/application/useOrganizationProfile";
import type { Organization } from "@/context/backoffice/organization/domain/Organization";

function ProfileSkeleton() {
  return (
    <div
      className="organization-profile__skeleton bg-card border-border flex flex-col gap-3 rounded-lg border p-4"
      data-testid="organization-profile__skeleton"
    >
      <div className="bg-muted h-6 w-48 animate-pulse rounded" />
      <div className="bg-muted h-4 w-72 animate-pulse rounded" />
      <div className="bg-muted h-4 w-40 animate-pulse rounded" />
    </div>
  );
}

function ProfileFields({ organization }: Readonly<{ organization: Organization }>) {
  const t = useTranslations("organization");
  const dates = useDateTimeProvider();
  return (
    <section
      className="organization-profile bg-card border-border flex flex-col gap-4 rounded-lg border p-4"
      aria-labelledby="organization-profile__name"
      data-testid="organization-profile"
    >
      <h2
        id="organization-profile__name"
        className="text-foreground text-lg font-semibold break-words"
        data-testid="organization-profile__name"
      >
        {organization.name}
      </h2>
      <dl className="organization-profile__fields grid gap-4 text-sm sm:grid-cols-2">
        <div className="organization-profile__field min-w-0">
          <dt className="text-muted-foreground text-xs font-medium uppercase">{t("profile.id")}</dt>
          <dd className="mt-0.5 flex min-w-0 items-center gap-2">
            <span className="font-mono text-xs break-all" data-testid="organization-profile__id">
              {organization.id}
            </span>
            <CopyButton
              value={organization.id}
              label={t("profile.copyId")}
              iconOnly
              testId="organization-profile__copy-id"
            />
          </dd>
        </div>
        <div className="organization-profile__field min-w-0">
          <dt className="text-muted-foreground text-xs font-medium uppercase">
            {t("profile.created")}
          </dt>
          <dd className="mt-0.5" data-testid="organization-profile__created-at">
            {dates.formatIsoToLocalDateTime(organization.createdAt)}
          </dd>
        </div>
      </dl>
    </section>
  );
}

/**
 * The organization's profile: its name, its id and when it was created — everything the organization holds
 * today. The read is the page's (it also decides whether the members are asked for), so it is handed in.
 */
export function OrganizationProfileCard({
  profile,
}: Readonly<{ profile: OrganizationProfileState }>) {
  const t = useTranslations("organization");
  const { state, organization, problem, reload } = profile;
  const rootRef = useRef<HTMLDivElement>(null);

  // The button leaves with the error it answers, so the focus moves before it does.
  const readAgain = (): void => {
    rootRef.current?.focus();
    reload();
  };

  return (
    <div
      ref={rootRef}
      tabIndex={-1}
      className="organization__profile outline-none"
      data-testid="organization__profile"
    >
      <AsyncBoundary
        state={state}
        data={organization ?? undefined}
        error={problem ?? undefined}
        loading={<ProfileSkeleton />}
        errorAction={
          <Button
            type="button"
            variant="outline"
            size="sm"
            onClick={readAgain}
            title={t("profile.retryHint")}
            aria-label={t("profile.retryHint")}
            data-testid="organization-profile__retry"
          >
            {t("retry")}
          </Button>
        }
      >
        {(loaded) => <ProfileFields organization={loaded} />}
      </AsyncBoundary>
    </div>
  );
}
