"use client";

import { useEffect, useRef } from "react";
import { useRouter } from "next/navigation";
import { useLocale, useTranslations } from "next-intl";
import { Button } from "@/components/ui/button";
import { cn } from "@/components/cn";
import { Locale, SUPPORTED_LOCALES } from "@/context/shared/i18n/domain/Locale";
import { writeLocaleCookie } from "@/context/shared/i18n/infrastructure/writeLocaleCookie";
import { announce, ensureAnnouncer } from "./liveAnnouncer";

export interface LanguageSwitcherProps {
  /** Forwarded to the group; each button appends its own locale (`<testId>--es`). */
  testId: string;
  className?: string;
}

/** Each language under its own name, so a reader finds theirs whatever language the page is in. */
const AUTONYM: Record<Locale, string> = {
  [Locale.EN]: "English",
  [Locale.ES]: "Español",
};

/**
 * Chooses the language of the application: one button per language, the current one pressed.
 *
 * The choice is written to the cookie the server resolves a request's language from, and the page is
 * refreshed in place rather than reloaded: the server renders the same URL in the new language while
 * the client keeps its state, so what was typed survives and the focus stays on the button pressed.
 *
 * The change is announced once, in the new language, when it has arrived — by the instance that was
 * operated, since a page can hold more than one.
 */
export function LanguageSwitcher({ testId, className }: Readonly<LanguageSwitcherProps>) {
  const router = useRouter();
  const current = useLocale();
  const t = useTranslations("components");
  const requested = useRef<Locale | null>(null);

  useEffect(ensureAnnouncer, []);

  useEffect(() => {
    if (requested.current !== current) return;
    requested.current = null;
    announce(t("language.changed"));
  }, [current, t]);

  const choose = (locale: Locale): void => {
    if (locale === current || !writeLocaleCookie(locale)) return;
    requested.current = locale;
    router.refresh();
  };

  return (
    <div
      role="group"
      lang={current}
      aria-label={t("language.label")}
      className={cn("language-switcher flex items-center gap-1", className)}
      data-testid={testId}
    >
      {SUPPORTED_LOCALES.map((locale) => (
        <Button
          key={locale}
          type="button"
          variant={locale === current ? "outline" : "ghost"}
          size="sm"
          lang={locale}
          aria-pressed={locale === current}
          title={AUTONYM[locale]}
          onClick={() => choose(locale)}
          data-testid={`${testId}--${locale}`}
        >
          {AUTONYM[locale]}
        </Button>
      ))}
    </div>
  );
}
