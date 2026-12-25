import type { Metadata } from "next";
import { getTranslations } from "next-intl/server";
import type { ReactNode } from "react";

export async function generateMetadata(): Promise<Metadata> {
  const t = await getTranslations("routes");
  return {
    title: t("status"),
  };
}

export default function StatusLayout({ children }: Readonly<{ children: ReactNode }>) {
  return children;
}
