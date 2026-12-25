"use client";

import { useLocale, useTranslations } from "next-intl";
import { Sun, Moon, Monitor, type LucideIcon } from "lucide-react";
import { Button } from "@/components/ui/button";
import { Theme } from "@/context/shared/theme/domain/Theme";
import { useThemePreference } from "@/context/shared/preferences/application/useThemePreference";
import { cn } from "@/components/cn";
import { useHydrated } from "@/components/useHydrated";

export interface ThemeToggleProps {
  /** Forwarded to the rendered button as `data-testid`. */
  testId?: string;
  className?: string;
}

/**
 * Cycles the active theme light → dark → system → light. The choice is applied at once and, for a
 * signed-in person, stored with their preferences.
 *
 * The icon reflects the CURRENT chosen theme; the `title` / `aria-label`
 * describe the NEXT action so assistive tech announces what a click will do.
 * A mounted guard renders a neutral placeholder until the first client effect
 * runs, so the server markup (theme unknown) never mismatches the hydrated
 * client (theme resolved) — without it React would warn and flash the wrong
 * icon.
 */

const NEXT_THEME: Record<Theme, Theme> = {
  [Theme.LIGHT]: Theme.DARK,
  [Theme.DARK]: Theme.SYSTEM,
  [Theme.SYSTEM]: Theme.LIGHT,
};

const ICON_FOR_THEME: Record<Theme, LucideIcon> = {
  [Theme.LIGHT]: Sun,
  [Theme.DARK]: Moon,
  [Theme.SYSTEM]: Monitor,
};

export function ThemeToggle({ testId, className }: Readonly<ThemeToggleProps>) {
  const { theme: current, choose } = useThemePreference();
  const mounted = useHydrated();
  const locale = useLocale();
  const t = useTranslations("components");
  const nextAction: Record<Theme, string> = {
    [Theme.LIGHT]: t("theme.toDark"),
    [Theme.DARK]: t("theme.toSystem"),
    [Theme.SYSTEM]: t("theme.toLight"),
  };

  // Until mounted the chosen theme is unknown on the client, so render a
  // stable, theme-neutral placeholder that matches the server output.
  const Icon = mounted ? ICON_FOR_THEME[current] : Monitor;
  const label = mounted ? nextAction[current] : t("theme.toggle");

  return (
    <Button
      type="button"
      variant="ghost"
      size="icon-sm"
      // Its copy follows the reader, and a surface around it may still declare itself English.
      lang={locale}
      aria-label={label}
      title={label}
      data-testid={testId}
      // From the theme shown at dispatch, not at the last render: two quick clicks move two steps.
      // An unknown stored value reads as `system`, so a click recovers to a valid theme.
      onClick={() => choose((active) => NEXT_THEME[active])}
      className={cn("theme-toggle", className)}
    >
      <Icon className="size-4" aria-hidden />
      <span className="sr-only">{label}</span>
    </Button>
  );
}
