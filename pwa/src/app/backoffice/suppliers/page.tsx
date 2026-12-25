import type { Metadata } from "next";
import { useTranslations } from "next-intl";
import { getTranslations } from "next-intl/server";
import { PlannedModulePage } from "@/app/backoffice/_components/PlannedModulePage";
import { PlannedModules } from "@/app/backoffice/_lib/plannedModules";

export async function generateMetadata(): Promise<Metadata> {
  const t = await getTranslations("routes");
  return { title: t("suppliers") };
}

export default function SuppliersPage() {
  const t = useTranslations("routes");
  const shell = useTranslations("shell");
  return (
    <PlannedModulePage
      module={PlannedModules.SUPPLIERS}
      heading={t("suppliers")}
      summary={shell("planned.summary.suppliers")}
    />
  );
}
