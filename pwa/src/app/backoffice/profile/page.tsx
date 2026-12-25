import type { Metadata } from "next";
import { getTranslations } from "next-intl/server";
import { ProfileView } from "./_components/ProfileView";
import { SurfaceLanguage } from "@/context/shared/i18n/infrastructure/ui/SurfaceLanguage";

export async function generateMetadata(): Promise<Metadata> {
  const t = await getTranslations("routes");
  return {
    title: t("profile"),
    robots: { index: false, follow: false },
  };
}

/**
 * Landing page of the account area. The back-office layout already wraps every child
 * in `RequireAuth`, so this page inherits the auth guard and needs no permission gate:
 * every identity reads and changes its own account.
 */
export default function ProfilePage() {
  return (
    <SurfaceLanguage lang="en">
      <ProfileView />
    </SurfaceLanguage>
  );
}
