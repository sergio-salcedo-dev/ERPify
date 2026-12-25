import type { Metadata } from "next";
import { getTranslations } from "next-intl/server";
import { LoginForm } from "../_components/LoginForm";

export async function generateMetadata(): Promise<Metadata> {
  const t = await getTranslations("routes");
  return {
    title: t("signIn"),
  };
}

export default function LoginPage() {
  return <LoginForm />;
}
