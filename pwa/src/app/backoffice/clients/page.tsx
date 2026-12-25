import type { Metadata } from "next";
import { useTranslations } from "next-intl";
import { getTranslations } from "next-intl/server";
import { PlannedModulePage } from "@/app/backoffice/_components/PlannedModulePage";
import { PlannedModules } from "@/app/backoffice/_lib/plannedModules";

export async function generateMetadata(): Promise<Metadata> {
  const t = await getTranslations("routes");
  return { title: t("clients") };
}

export default function ClientsPage() {
  const t = useTranslations("routes");
  const shell = useTranslations("shell");
  return (
    <PlannedModulePage
      module={PlannedModules.CLIENTS}
      heading={t("clients")}
      summary={shell("planned.summary.clients")}
    />
  );
}
