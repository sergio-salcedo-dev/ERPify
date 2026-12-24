"use client";

import Link from "next/link";
import { EmptyState } from "@/components/erpify";
import { Can } from "@/context/shared/access/infrastructure/ui";
import { Permission } from "@/context/shared/access/domain/Permission";
import { safeHref } from "@/context/shared/navigation/domain/safeHref";
import { userRoutes } from "@/app/backoffice/users/_lib/userRoutes";
import { OrganizationProfileCard } from "./OrganizationProfileCard";
import { OrganizationMembers } from "./OrganizationMembers";

/**
 * The organization page: the profile, then the members. The two halves are gated apart because they are
 * governed apart — the member list states people's email, roles and status, so it needs the permission of the
 * users register, and a session without it still reads the profile. Each half asks the API on mount, so the
 * gate is what keeps a refused session from asking at all.
 */
export function OrganizationView() {
  return (
    <div className="organization flex flex-col gap-6" data-testid="organization">
      <header className="organization__header min-w-0">
        <h1
          className="text-foreground text-xl font-semibold tracking-tight sm:text-2xl"
          data-testid="organization__title"
        >
          My organization
        </h1>
        <p className="text-muted-foreground mt-1 text-sm" data-testid="organization__subtitle">
          The organization you belong to and the people who are part of it.
        </p>
      </header>

      <OrganizationProfileCard />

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
            Members
          </h2>
          <Can permission={Permission.USERS_READ}>
            <p className="text-muted-foreground mt-1 text-sm">
              Members are invited, suspended and removed in the{" "}
              <Link
                href={safeHref(userRoutes.list)}
                className="text-foreground underline underline-offset-2"
                data-testid="organization__users-link"
              >
                users register
              </Link>
              .
            </p>
          </Can>
        </div>
        <Can
          permission={Permission.USERS_READ}
          fallback={
            <EmptyState
              variant="permission-denied"
              heading="Members are restricted"
              description="You don't have permission to view the members of the organization."
            />
          }
        >
          <OrganizationMembers />
        </Can>
      </section>
    </div>
  );
}
