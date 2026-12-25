import type { Metadata } from "next";
import { useTranslations } from "next-intl";
import { getTranslations } from "next-intl/server";
import { PlannedModulePage } from "@/app/backoffice/_components/PlannedModulePage";
import { PlannedModules } from "@/app/backoffice/_lib/plannedModules";

export async function generateMetadata(): Promise<Metadata> {
  const t = await getTranslations("routes");
  return { title: t("quotes") };
}

export default function QuotesPage() {
  const t = useTranslations("routes");
  const shell = useTranslations("shell");
  return (
    <PlannedModulePage
      module={PlannedModules.QUOTES}
      heading={t("quotes")}
      summary={shell("planned.summary.quotes")}
    />
  );
}
