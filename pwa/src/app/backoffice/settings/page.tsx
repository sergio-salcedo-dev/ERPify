import type { Metadata } from "next";
import { useTranslations } from "next-intl";
import { getTranslations } from "next-intl/server";
import { PlannedModulePage } from "@/app/backoffice/_components/PlannedModulePage";
import { PlannedModules } from "@/app/backoffice/_lib/plannedModules";

export async function generateMetadata(): Promise<Metadata> {
  const t = await getTranslations("routes");
  return { title: t("settings") };
}

export default function SettingsPage() {
  const t = useTranslations("routes");
  return <PlannedModulePage module={PlannedModules.SETTINGS} heading={t("settings")} />;
}
