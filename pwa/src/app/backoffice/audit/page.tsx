import type { Metadata } from "next";
import { useTranslations } from "next-intl";
import { getTranslations } from "next-intl/server";
import { Suspense } from "react";
import { EmptyState } from "@/components/erpify";
import { Can } from "@/context/shared/access/infrastructure/ui";
import { Permission } from "@/context/shared/access/domain/Permission";
import { AuditInvestigationScreen } from "./_components/AuditInvestigationScreen";
import { AuditTimelineSkeleton } from "@/context/backoffice/audit/infrastructure/ui/AuditTimelineSkeleton";

export async function generateMetadata(): Promise<Metadata> {
  const t = await getTranslations("routes");
  return {
    title: t("audit"),
  };
}

/**
 * `/backoffice/audit` — the audit investigation admin UI over the 4.1 timeline read model. The screen
 * reads its whole state from URL params (`useSearchParams`), so it must sit under a Suspense boundary;
 * the fallback mirrors the timeline's loading skeleton to keep the first paint layout-stable. A session
 * without `auditTrail.read` gets the denial here and the screen never mounts, so no read it would be
 * refused leaves; the API's own check is what protects the data.
 */
export default function AuditPage() {
  const copy = useTranslations("audit");
  return (
    <Can
      permission={Permission.AUDIT_TRAIL_READ}
      fallback={
        <EmptyState
          variant="permission-denied"
          heading={copy("denied.heading")}
          description={copy("denied.description")}
        />
      }
    >
      <Suspense fallback={<AuditTimelineSkeleton />}>
        <AuditInvestigationScreen />
      </Suspense>
    </Can>
  );
}
