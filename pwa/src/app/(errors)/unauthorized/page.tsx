import type { Metadata } from "next";
import { getTranslations } from "next-intl/server";

export async function generateMetadata(): Promise<Metadata> {
  const t = await getTranslations("routes");
  return {
    title: t("unauthorized.title"),
    description: t("unauthorized.description"),
  };
}

// Reuses the same `<AccessDeniedScreen>` rendered by the Next 15+
// `app/forbidden.tsx` convention file, so the navigable URL and the
// `forbidden()`-driven boundary stay visually identical.
export { AccessDeniedScreen as default } from "@/context/shared/error/infrastructure/ui";
