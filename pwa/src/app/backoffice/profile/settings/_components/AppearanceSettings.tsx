"use client";

import { useId, useState } from "react";
import { useTranslations } from "next-intl";
import { Monitor, Moon, Sun, type LucideIcon } from "lucide-react";
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from "@/components/ui/card";
import { cn } from "@/components/cn";
import { useHydrated } from "@/components/useHydrated";
import { Theme } from "@/context/shared/theme/domain/Theme";
import { ThemeSaveState } from "@/context/shared/preferences/application/ThemePreferenceSync";
import { useThemePreference } from "@/context/shared/preferences/application/useThemePreference";

interface ThemeOption {
  value: Theme;
  label: string;
  hint: string;
  Icon: LucideIcon;
}

/**
 * The theme as a group of three radio buttons. A change is applied at once and stored with the
 * person's preferences; the line under the group says how the last change ended. That line is
 * plain text on purpose: the checked radio already reports the change to assistive technology, and
 * a failed save is announced by the toast that reports it.
 */
export function AppearanceSettings() {
  const t = useTranslations("preferences");
  const options: readonly ThemeOption[] = [
    { value: Theme.LIGHT, label: t("theme.light.label"), hint: t("theme.light.hint"), Icon: Sun },
    { value: Theme.DARK, label: t("theme.dark.label"), hint: t("theme.dark.hint"), Icon: Moon },
    {
      value: Theme.SYSTEM,
      label: t("theme.system.label"),
      hint: t("theme.system.hint"),
      Icon: Monitor,
    },
  ];
  const stateCopy: Record<ThemeSaveState, string> = {
    [ThemeSaveState.IDLE]: "",
    [ThemeSaveState.SAVING]: t("theme.saving"),
    [ThemeSaveState.SAVED]: t("theme.saved"),
    [ThemeSaveState.FAILED]: t("theme.failed"),
  };
  const { theme, choose, state: lastSave } = useThemePreference();
  // The save state is shared with every theme control. Until a change is made here, what it holds is
  // the outcome of a change made somewhere else, possibly minutes ago.
  const [changedHere, setChangedHere] = useState(false);
  const state = changedHere ? lastSave : ThemeSaveState.IDLE;
  const hydrated = useHydrated();
  const name = useId();
  const stateId = useId();

  return (
    <Card className="profile-settings__appearance" data-testid="profile-settings__appearance">
      <CardHeader>
        <CardTitle>{t("theme.title")}</CardTitle>
        <CardDescription>{t("theme.description")}</CardDescription>
      </CardHeader>
      <CardContent className="flex flex-col gap-4">
        <fieldset
          className="profile-settings__themes grid gap-3 sm:grid-cols-3"
          aria-describedby={stateId}
          data-testid="profile-settings__themes"
        >
          <legend className="text-foreground mb-3 text-sm font-medium">{t("theme.legend")}</legend>
          {options.map(({ value, label, hint, Icon }) => {
            const checked = hydrated && theme === value;
            const inputId = `${name}-${value}`;
            const hintId = `${inputId}-hint`;
            return (
              <div
                key={value}
                className={cn(
                  "profile-settings__theme border-border relative flex min-h-11 items-start gap-3 rounded-lg border p-3",
                  "has-[:focus-visible]:ring-ring has-[:focus-visible]:ring-2",
                  checked && "profile-settings__theme--selected border-primary bg-accent",
                )}
              >
                <input
                  id={inputId}
                  type="radio"
                  name={name}
                  value={value}
                  checked={checked}
                  onChange={() => {
                    setChangedHere(true);
                    choose(value);
                  }}
                  aria-describedby={hintId}
                  className="accent-primary mt-1 size-4"
                  data-testid={`profile-settings__theme--${value}`}
                />
                <div className="flex flex-col gap-1">
                  {/* The stretched pseudo-element makes the whole card the label's hit area. */}
                  <label
                    htmlFor={inputId}
                    className="text-foreground flex cursor-pointer items-center gap-2 text-sm font-medium after:absolute after:inset-0"
                  >
                    <Icon className="size-4" aria-hidden />
                    {label}
                  </label>
                  <span id={hintId} className="text-muted-foreground text-xs leading-relaxed">
                    {hint}
                  </span>
                </div>
              </div>
            );
          })}
        </fieldset>
        <p
          id={stateId}
          className="profile-settings__state text-muted-foreground min-h-5 text-xs"
          data-testid="profile-settings__state"
          data-state={state}
        >
          {stateCopy[state]}
        </p>
      </CardContent>
    </Card>
  );
}
