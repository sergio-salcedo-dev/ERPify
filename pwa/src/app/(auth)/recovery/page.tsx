import type { Metadata } from "next";
import { getTranslations } from "next-intl/server";
import { RecoveryRedeemForm } from "../_components/RecoveryRedeemForm";

export async function generateMetadata(): Promise<Metadata> {
  const t = await getTranslations("routes");
  return {
    title: t("recovery"),
  };
}

export default function RecoveryPage() {
  return (
    <div lang="en">
      <RecoveryRedeemForm />
    </div>
  );
}
