import type { Metadata } from "next";
import { getTranslations } from "next-intl/server";
import { EmptyState } from "@/components/erpify";
import { Can } from "@/context/shared/access/infrastructure/ui";
import { Permission } from "@/context/shared/access/domain/Permission";
import { OrganizationView } from "./_components/OrganizationView";
import { SurfaceLanguage } from "@/context/shared/i18n/infrastructure/ui/SurfaceLanguage";

export async function generateMetadata(): Promise<Metadata> {
  const t = await getTranslations("routes");
  return {
    title: t("organization"),
  };
}

export default function OrganizationPage() {
  return (
    <SurfaceLanguage lang="en">
      <Can
        permission={Permission.ORGANIZATION_READ}
        fallback={
          <EmptyState
            variant="permission-denied"
            heading="Access denied"
            description="You don't have permission to view the organization."
          />
        }
      >
        <OrganizationView />
      </Can>
    </SurfaceLanguage>
  );
}
