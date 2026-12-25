import type { Metadata } from "next";
import { useTranslations } from "next-intl";
import { getTranslations } from "next-intl/server";
import { PlannedModulePage } from "@/app/backoffice/_components/PlannedModulePage";
import { PlannedModules } from "@/app/backoffice/_lib/plannedModules";

export async function generateMetadata(): Promise<Metadata> {
  const t = await getTranslations("routes");
  return { title: t("invoices") };
}

export default function InvoicesPage() {
  const t = useTranslations("routes");
  const shell = useTranslations("shell");
  return (
    <PlannedModulePage
      module={PlannedModules.INVOICES}
      heading={t("invoices")}
      summary={shell("planned.summary.invoices")}
    />
  );
}
