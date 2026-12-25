import type { Metadata } from "next";
import { getTranslations } from "next-intl/server";
import { RecoveryRedeemForm } from "../_components/RecoveryRedeemForm";
import { SurfaceLanguage } from "@/context/shared/i18n/infrastructure/ui/SurfaceLanguage";

export async function generateMetadata(): Promise<Metadata> {
  const t = await getTranslations("routes");
  return {
    title: t("recovery"),
  };
}

export default function RecoveryPage() {
  return (
    <SurfaceLanguage lang="en">
      <RecoveryRedeemForm />
    </SurfaceLanguage>
  );
}
