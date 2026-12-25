import type { Metadata } from "next";
import { getTranslations } from "next-intl/server";
import { ForgotPasswordForm } from "../_components/ForgotPasswordForm";
import { SurfaceLanguage } from "@/context/shared/i18n/infrastructure/ui/SurfaceLanguage";

export async function generateMetadata(): Promise<Metadata> {
  const t = await getTranslations("routes");
  return {
    title: t("forgotPassword"),
  };
}

export default function ForgotPasswordPage() {
  return (
    <SurfaceLanguage lang="en">
      <ForgotPasswordForm />
    </SurfaceLanguage>
  );
}
