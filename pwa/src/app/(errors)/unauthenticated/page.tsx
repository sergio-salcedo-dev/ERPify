import type { Metadata } from "next";
import { getTranslations } from "next-intl/server";

export async function generateMetadata(): Promise<Metadata> {
  const t = await getTranslations("routes");
  return {
    title: t("unauthenticated.title"),
    description: t("unauthenticated.description"),
  };
}

// Reuses the same `<SignInRequiredScreen>` rendered by the Next 15+
// `app/unauthorized.tsx` convention file, so the navigable URL and the
// `unauthorized()`-driven boundary stay visually identical.
export { SignInRequiredScreen as default } from "@/context/shared/error/infrastructure/ui";
