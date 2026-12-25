"use client";

import Link from "next/link";
import { useTranslations } from "next-intl";
import { EmptyState, SLOT, SlottedMessage } from "@/components/erpify";
import { Can } from "@/context/shared/access/infrastructure/ui";
import { Permission } from "@/context/shared/access/domain/Permission";
import { safeHref } from "@/context/shared/navigation/domain/safeHref";
import { ViewStatus } from "@/context/shared/view-state/domain/ViewState";
import { useOrganizationProfile } from "@/context/backoffice/organization/application/useOrganizationProfile";
import { OrganizationProblemType } from "@/context/backoffice/organization/domain/OrganizationProblemType";
import { userRoutes } from "@/app/backoffice/users/_lib/userRoutes";
import { OrganizationProfileCard } from "./OrganizationProfileCard";
import { OrganizationMembers } from "./OrganizationMembers";

function Header() {
  const t = useTranslations("organization");
  const routes = useTranslations("routes");
  return (
    <header className="organization__header min-w-0">
      <h1
        className="text-foreground text-xl font-semibold tracking-tight sm:text-2xl"
        data-testid="organization__title"
      >
        {routes("organization")}
      </h1>
      <p className="text-muted-foreground mt-1 text-sm" data-testid="organization__subtitle">
        {t("subtitle")}
      </p>
    </header>
  );
}

/**
 * The organization page: the profile, then the members. The two halves are gated apart because they are
 * governed apart — the member list states people's email, roles and status, so it needs the permission of the
 * users register, and a session without it still reads the profile.
 *
 * The profile is read first and decides what follows. An account that belongs to no organization gets one
 * explanation and nothing to retry, and the members are never asked for: that request would only repeat the
 * same answer in a second error block. Until the profile has answered, the member list is not mounted — it
 * asks on mount — and from then on it stays: re-reading the profile does not send the reader back to the
 * first page of members.
 */
export function OrganizationView() {
  const t = useTranslations("organization");
  const profile = useOrganizationProfile();

  const belongsToNone =
    profile.state === ViewStatus.ERROR &&
    profile.problem?.type === OrganizationProblemType.NOT_FOUND;

  return (
    <div className="organization flex flex-col gap-6" data-testid="organization">
      <Header />

      {belongsToNone ? (
        <div data-testid="organization__no-membership">
          <EmptyState
            variant="first-run"
            heading={t("none.title")}
            description={t("none.detail")}
          />
        </div>
      ) : (
        <OrganizationProfileCard profile={profile} />
      )}

      {belongsToNone || !profile.hasAnswered ? null : (
        <section
          className="organization__members flex flex-col gap-3"
          aria-labelledby="organization__members-heading"
          data-testid="organization__members"
        >
          <div className="organization__members-header min-w-0">
            <h2
              id="organization__members-heading"
              className="text-foreground text-base font-semibold"
            >
              {t("members.title")}
            </h2>
            <Can permission={Permission.USERS_READ}>
              <p className="text-muted-foreground mt-1 text-sm">
                <SlottedMessage message={t("members.managedIn", { register: SLOT })}>
                  <Link
                    href={safeHref(userRoutes.list)}
                    className="text-foreground underline underline-offset-2"
                    data-testid="organization__users-link"
                  >
                    {t("members.register")}
                  </Link>
                </SlottedMessage>
              </p>
            </Can>
          </div>
          <Can
            permission={Permission.USERS_READ}
            fallback={
              <EmptyState
                variant="permission-denied"
                heading={t("members.restricted")}
                description={t("members.restrictedDetail")}
              />
            }
          >
            <OrganizationMembers />
          </Can>
        </section>
      )}
    </div>
  );
}
