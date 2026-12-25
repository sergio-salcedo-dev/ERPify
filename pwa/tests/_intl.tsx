import type { ReactElement, ReactNode } from "react";
import {
  render,
  renderHook,
  type RenderHookResult,
  type RenderResult,
} from "@testing-library/react";
import { NextIntlClientProvider } from "next-intl";
import { Locale } from "@/context/shared/i18n/domain/Locale";
import { CATALOGUES } from "@/context/shared/i18n/infrastructure/catalogues";

function intlWrapper(locale: Locale) {
  return function IntlWrapper({ children }: Readonly<{ children: ReactNode }>) {
    return (
      <NextIntlClientProvider locale={locale} messages={CATALOGUES[locale]} timeZone="UTC">
        {children}
      </NextIntlClientProvider>
    );
  };
}

/**
 * Renders under the provider the root layout mounts, with the REAL catalogue of the locale. A copy
 * assertion therefore still reads the sentence a person is shown: rewording a catalogue entry reds the
 * test that quotes it, which a translator stub echoing keys would never do.
 */
export function renderWithIntl(ui: ReactElement, locale: Locale = Locale.EN): RenderResult {
  return render(ui, { wrapper: intlWrapper(locale) });
}

/** The same provider for a hook that reads copy. */
export function renderHookWithIntl<Result>(
  hook: () => Result,
  locale: Locale = Locale.EN,
): RenderHookResult<Result, unknown> {
  return renderHook(hook, { wrapper: intlWrapper(locale) });
}
