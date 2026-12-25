import type { Metadata } from "next";
import { getTranslations } from "next-intl/server";
import { ForgotPasswordForm } from "../_components/ForgotPasswordForm";

export async function generateMetadata(): Promise<Metadata> {
  const t = await getTranslations("routes");
  return {
    title: t("forgotPassword"),
  };
}

export default function ForgotPasswordPage() {
  return (
    <div lang="en">
      <ForgotPasswordForm />
    </div>
  );
}
