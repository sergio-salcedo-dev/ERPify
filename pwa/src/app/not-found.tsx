// Next.js convention: global 404 fallback. The actual UI lives in the
// error module's infrastructure/ui layer; this file is the thin Next
// binding, and names the page the way the other error routes do.
import type { Metadata } from "next";
import { getTranslations } from "next-intl/server";

export { NotFoundScreen as default } from "@/context/shared/error/infrastructure/ui";

export async function generateMetadata(): Promise<Metadata> {
  const t = await getTranslations("routes");
  return {
    title: t("notFound.title"),
    description: t("notFound.description"),
  };
}
