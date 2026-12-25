import type { Metadata } from "next";
import { useTranslations } from "next-intl";
import { getTranslations } from "next-intl/server";
import { PlannedModulePage } from "@/app/backoffice/_components/PlannedModulePage";
import { PlannedModules } from "@/app/backoffice/_lib/plannedModules";

export async function generateMetadata(): Promise<Metadata> {
  const t = await getTranslations("routes");
  return { title: t("pavementStudies") };
}

export default function PavementStudiesPage() {
  const t = useTranslations("routes");
  return (
    <PlannedModulePage module={PlannedModules.PAVEMENT_STUDIES} heading={t("pavementStudies")} />
  );
}
