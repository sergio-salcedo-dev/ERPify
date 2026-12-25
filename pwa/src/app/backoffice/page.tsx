import type { Metadata } from "next";
import { useTranslations } from "next-intl";
import { getTranslations } from "next-intl/server";
import { RecoveryRedeemedNextStep } from "./_components/RecoveryRedeemedNextStep";
import { DashboardQuickAccess } from "./_components/DashboardQuickAccess";

export async function generateMetadata(): Promise<Metadata> {
  const t = await getTranslations("routes");
  return {
    title: t("dashboard"),
  };
}

export default function BackOfficeDashboard() {
  const shell = useTranslations("shell");
  const routes = useTranslations("routes");
  return (
    <div className="dashboard flex flex-col gap-6">
      <h1 className="dashboard__title text-foreground text-2xl font-semibold tracking-tight">
        {routes("dashboard")}
      </h1>

      <RecoveryRedeemedNextStep />

      <div className="dashboard__empty border-border flex flex-col gap-1 rounded-lg border border-dashed px-4 py-3">
        <p className="dashboard__empty-lead text-foreground text-sm font-semibold">
          {shell("dashboard.emptyTitle")}
        </p>
        <p className="dashboard__empty-detail text-muted-foreground max-w-prose text-sm">
          {shell("dashboard.emptyDetail")}
        </p>
      </div>

      <DashboardQuickAccess />
    </div>
  );
}
