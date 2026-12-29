import type { Metadata } from "next";
import { getTranslations } from "next-intl/server";
import { SignInReason } from "@/context/shared/access/domain/SignInReason";
import { LoginForm } from "../_components/LoginForm";

export async function generateMetadata(): Promise<Metadata> {
  const t = await getTranslations("routes");
  return {
    title: t("signIn"),
  };
}

export default async function LoginPage({
  searchParams,
}: Readonly<{ searchParams: Promise<{ reason?: string | string[] }> }>) {
  const { reason } = await searchParams;
  return <LoginForm accessUnconfirmed={reason === SignInReason.ACCESS_UNCONFIRMED} />;
}
