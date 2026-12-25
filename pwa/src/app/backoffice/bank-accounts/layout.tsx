import type { Metadata } from "next";
import { getTranslations } from "next-intl/server";
import { SurfaceLanguage } from "@/context/shared/i18n/infrastructure/ui/SurfaceLanguage";

// This segment's page is a Client Component, and `generateMetadata` is server-only. The layout is the
// seam that keeps the title declarative — see `tests/backoffice-route-titles.test.ts` for why a
// route without one arrives unnamed for assistive technology.
export async function generateMetadata(): Promise<Metadata> {
  const t = await getTranslations("routes");
  return {
    title: t("bankAccounts"),
  };
}

export default function BankAccountsLayout({ children }: Readonly<{ children: React.ReactNode }>) {
  return <SurfaceLanguage lang="en">{children}</SurfaceLanguage>;
}
