import type { Metadata } from "next";
import { useTranslations } from "next-intl";
import { getTranslations } from "next-intl/server";
import { PlannedModulePage } from "@/app/backoffice/_components/PlannedModulePage";
import { PlannedModules } from "@/app/backoffice/_lib/plannedModules";

export async function generateMetadata(): Promise<Metadata> {
  const t = await getTranslations("routes");
  return { title: t("purchaseOrders") };
}

export default function PurchaseOrdersPage() {
  const t = useTranslations("routes");
  return (
    <PlannedModulePage module={PlannedModules.PURCHASE_ORDERS} heading={t("purchaseOrders")} />
  );
}
