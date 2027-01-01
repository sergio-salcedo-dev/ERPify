import { beforeEach, describe, expect, it, vi } from "vitest";

vi.mock("next-intl/server", () => import("../../../../_intlServer"));
import { fireEvent, screen, within } from "@testing-library/react";
import { Theme } from "@/context/shared/theme/domain/Theme";
import { ThemeSaveState } from "@/context/shared/preferences/application/ThemePreferenceSync";

const preference = vi.hoisted(() => ({
  theme: "system" as string,
  state: "idle" as string,
  choose: vi.fn(),
}));
vi.mock("@/context/shared/preferences/application/useThemePreference", () => ({
  useThemePreference: () => preference,
}));

vi.mock("next/navigation", () => ({ useRouter: () => ({ refresh: vi.fn() }) }));

import SettingsPage, { generateMetadata } from "@/app/backoffice/profile/settings/page";
import { Locale } from "@/context/shared/i18n/domain/Locale";
import { renderWithIntl } from "../../../../_intl";

beforeEach(() => {
  preference.theme = Theme.SYSTEM;
  preference.state = ThemeSaveState.IDLE;
  preference.choose.mockReset();
});

describe("Backoffice profile settings page", () => {
  it("renders the settings surface heading", () => {
    renderWithIntl(<SettingsPage />);

    // The heading matches the route's title, so the tab and the page name one surface.
    expect(screen.getByRole("heading", { level: 1, name: "Profile settings" })).toBeInTheDocument();
  });

  it("declares the settings page title in its metadata", async () => {
    // Distinct from `/backoffice/settings`, whose heading is "Settings": two routes
    // resolving one title leave `document.title` unchanged, and the announcer silent.
    const metadata = await generateMetadata();
    expect(metadata.title).toBe("Profile settings");
  });

  it("offers the three themes as one named radio group with the current one checked", () => {
    preference.theme = Theme.DARK;

    renderWithIntl(<SettingsPage />);

    const group = screen.getByRole("group", { name: "Theme" });
    const radios = within(group).getAllByRole("radio");
    expect(radios.map((radio) => radio.getAttribute("value"))).toEqual(["light", "dark", "system"]);
    expect(within(group).getByRole("radio", { name: "Dark" })).toBeChecked();
    expect(within(group).getByRole("radio", { name: "Light" })).not.toBeChecked();
    expect(within(group).getByRole("radio", { name: "System" })).toHaveAccessibleDescription(
      "Follow the setting of the device you are using.",
    );
    // One `name` across the three is what makes them a single arrow-key group.
    expect(new Set(radios.map((radio) => radio.getAttribute("name"))).size).toBe(1);
  });

  it("hands the chosen theme to the preference and nothing else", () => {
    renderWithIntl(<SettingsPage />);

    fireEvent.click(screen.getByTestId("profile-settings__theme--light"));

    expect(preference.choose).toHaveBeenCalledExactlyOnceWith(Theme.LIGHT);
  });

  it.each([ThemeSaveState.SAVING, ThemeSaveState.SAVED, ThemeSaveState.FAILED])(
    "says nothing about a change made elsewhere before the page was opened (%s)",
    (state) => {
      // What a header toggle minutes ago left behind is not this page's news.
      preference.state = state;

      renderWithIntl(<SettingsPage />);

      const line = screen.getByTestId("profile-settings__state");
      expect(line).toHaveTextContent("");
      expect(line).toHaveAttribute("data-state", ThemeSaveState.IDLE);
    },
  );

  it.each([
    [ThemeSaveState.IDLE, ""],
    [ThemeSaveState.SAVING, "Saving…"],
    [ThemeSaveState.SAVED, "Saved to your account."],
    [
      ThemeSaveState.FAILED,
      "We couldn't confirm that it was saved. Your previous theme was restored.",
    ],
  ])("says how a change made on this page ended (%s)", (state, copy) => {
    const view = renderWithIntl(<SettingsPage />);
    fireEvent.click(screen.getByTestId("profile-settings__theme--light"));
    preference.state = state;
    view.rerender(<SettingsPage />);

    const line = screen.getByTestId("profile-settings__state");
    expect(line).toHaveTextContent(copy);
    expect(line).toHaveAttribute("data-state", state);
    // Plain text: the checked radio and the failure toast already carry the announcement.
    expect(line).not.toHaveAttribute("role");
    expect(line).not.toHaveAttribute("aria-live");
    expect(screen.getByRole("group", { name: "Theme" })).toHaveAccessibleDescription(copy);
  });

  it("offers the language beside the theme, and speaks the one the reader chose", () => {
    renderWithIntl(<SettingsPage />, Locale.ES);

    expect(screen.getByRole("heading", { level: 1, name: "Ajustes del perfil" })).toBeVisible();
    expect(screen.getByRole("radio", { name: /^Oscuro/ })).toBeInTheDocument();
    const languages = within(screen.getByRole("group", { name: "Idioma" }));
    expect(languages.getByRole("button", { pressed: true })).toHaveAccessibleName("Español");
  });
});
