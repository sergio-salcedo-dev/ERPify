import type { Metadata } from "next";
import { AppearanceSettings } from "./_components/AppearanceSettings";

export const metadata: Metadata = {
  title: "Profile settings",
  robots: { index: false, follow: false },
};

/**
 * The signed-in person's own preferences. The backoffice layout already wraps every child in
 * `RequireAuth`, so this page inherits the auth guard.
 */
export default function SettingsPage() {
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
          Profile settings
        </h1>
        <p className="text-muted-foreground max-w-2xl text-sm leading-relaxed">
          How ERPify looks for you. Your choice is saved to your account and follows you to every
          device you sign in on.
        </p>
      </header>

      <AppearanceSettings />
    </div>
  );
}
