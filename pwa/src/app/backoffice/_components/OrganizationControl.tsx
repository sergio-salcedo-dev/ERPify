"use client";

import { useTranslations } from "next-intl";
import { Building2, ChevronsUpDown } from "lucide-react";
import { TruncatedText } from "@/components/erpify";
import { cn } from "@/components/cn";
import { Button } from "@/components/ui/button";
import { useSession } from "@/context/shared/access/application/useSession";
import {
  activeMembership,
  hasSeveralOrganizations,
} from "@/context/shared/access/domain/memberships";

interface OrganizationControlProps {
  /** Opens the list. Read only by somebody of several organizations: with one there is nothing to open. */
  onOpen: () => void;
  testId: string;
  className?: string;
}

/** Which organization every page is showing, and the way to another for whoever belongs to several. */
export function OrganizationControl({
  onOpen,
  testId,
  className,
}: Readonly<OrganizationControlProps>) {
  const t = useTranslations("shell.organization");
  const { session } = useSession();
  const active = session ? activeMembership(session.user) : undefined;
  if (!session || !active) return null;

  if (!hasSeveralOrganizations(session.user)) {
    return (
      <p
        className={cn("organization-control flex min-w-0 items-center gap-1.5 text-sm", className)}
        data-testid={testId}
      >
        <Building2 className="text-muted-foreground size-4 shrink-0" aria-hidden="true" />
        <span className="sr-only">{t("label")}</span>{" "}
        <TruncatedText value={active.organizationName} className="min-w-0" />
      </p>
    );
  }

  return (
    <Button
      type="button"
      variant="outline"
      aria-haspopup="dialog"
      title={active.organizationName}
      onClick={onOpen}
      data-testid={testId}
      className={cn("organization-control min-w-0 shrink justify-start", className)}
    >
      <Building2 className="text-muted-foreground" aria-hidden="true" />
      <span className="sr-only">{t("label")}</span>{" "}
      <span className="organization-control__name min-w-0 truncate">{active.organizationName}</span>{" "}
      <span className="sr-only">{t("change")}</span>
      <ChevronsUpDown className="text-muted-foreground" aria-hidden="true" />
    </Button>
  );
}
