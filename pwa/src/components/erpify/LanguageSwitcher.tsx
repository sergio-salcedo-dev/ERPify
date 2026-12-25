"use client";

import { useEffect } from "react";
import { useRouter } from "next/navigation";
import { useLocale, useTranslations } from "next-intl";
import { Button } from "@/components/ui/button";
import { cn } from "@/components/cn";
import { Locale, SUPPORTED_LOCALES } from "@/context/shared/i18n/domain/Locale";
import { useLanguagePreference } from "@/context/shared/preferences/application/useLanguagePreference";
import { writeLocaleCookie } from "@/context/shared/i18n/infrastructure/localeCookie";
import { toastNotifier } from "@/context/shared/notification/infrastructure/Toast";
import { awaitLanguage, takeArrival } from "./languageArrival";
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

/** One message at a time, however often the button is pressed. */
const TOAST_ID = "language-switcher";

/**
 * Chooses the language of the application: one button per language, the current one pressed.
 *
 * The choice is written to the cookie the server resolves a request's language from, handed to the
 * preferences of the signed-in person so it follows them to their other devices, and the page is
 * refreshed in place rather than reloaded: the server renders the same URL in the new language while
 * the client keeps its state, so what was typed survives and the focus stays on the button pressed.
 * That holds for a refresh that succeeds: when one fails the framework reloads the page, which is why a
 * switch is refused while the browser is offline.
 *
 * The current language can be pressed too. It stores a language the page only inferred, and brings a page
 * holding parts in both up to date.
 *
 * The change is announced once, in the new language, when it has arrived, by whichever switcher is mounted
 * by then.
 */
export function LanguageSwitcher({ testId, className }: Readonly<LanguageSwitcherProps>) {
  const router = useRouter();
  const current = useLocale();
  const t = useTranslations("components");
  const remember = useLanguagePreference();

  useEffect(ensureAnnouncer, []);

  useEffect(() => {
    if (takeArrival(current)) announce(t("language.changed"));
  }, [current, t]);

  const choose = (locale: Locale): void => {
    if (!navigator.onLine) {
      toastNotifier.warning(t("language.offline"), { id: TOAST_ID });
      return;
    }
    if (!writeLocaleCookie(locale)) {
      toastNotifier.warning(t("language.notStored"), { id: TOAST_ID });
      return;
    }
    remember(locale);
    awaitLanguage(locale === current ? null : locale);
    router.refresh();
  };

  return (
    <fieldset
      lang={current}
      className={cn("language-switcher flex items-center gap-1", className)}
      data-testid={testId}
    >
      <legend className="sr-only">{t("language.label")}</legend>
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
    </fieldset>
  );
}
