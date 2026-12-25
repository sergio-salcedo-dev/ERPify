import type { Metadata } from "next";
import { useTranslations } from "next-intl";
import { getTranslations } from "next-intl/server";
import { EmptyState } from "@/components/erpify";
import { Can } from "@/context/shared/access/infrastructure/ui";
import { Permission } from "@/context/shared/access/domain/Permission";
import { OrganizationView } from "./_components/OrganizationView";

export async function generateMetadata(): Promise<Metadata> {
  const t = await getTranslations("routes");
  return {
    title: t("organization"),
  };
}

export default function OrganizationPage() {
  const organization = useTranslations("organization");
  return (
    <Can
      permission={Permission.ORGANIZATION_READ}
      fallback={
        <EmptyState
          variant="permission-denied"
          heading={organization("denied.title")}
          description={organization("denied.view")}
        />
      }
    >
      <OrganizationView />
    </Can>
  );
}
