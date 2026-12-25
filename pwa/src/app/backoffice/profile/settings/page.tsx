import type { Metadata } from "next";
import { useTranslations } from "next-intl";
import { getTranslations } from "next-intl/server";
import { AppearanceSettings } from "./_components/AppearanceSettings";
import { LanguageSettings } from "./_components/LanguageSettings";

export async function generateMetadata(): Promise<Metadata> {
  const t = await getTranslations("routes");
  return {
    title: t("profileSettings"),
    robots: { index: false, follow: false },
  };
}

/**
 * The signed-in person's own preferences. The backoffice layout already wraps every child in
 * `RequireAuth`, so this page inherits the auth guard.
 */
export default function SettingsPage() {
  const preferences = useTranslations("preferences");
  const routes = useTranslations("routes");
  return (
    <div className="profile-settings flex flex-col gap-6">
      <header
        className="profile-settings__hero flex flex-col gap-2"
        data-testid="profile-settings__hero"
      >
        <h1
          className="text-foreground text-2xl font-semibold tracking-tight"
          data-testid="profile-settings__title"
        >
          {routes("profileSettings")}
        </h1>
        <p className="text-muted-foreground max-w-2xl text-sm leading-relaxed">
          {preferences("intro")}
        </p>
      </header>

      <AppearanceSettings />
      <LanguageSettings />
    </div>
  );
}
