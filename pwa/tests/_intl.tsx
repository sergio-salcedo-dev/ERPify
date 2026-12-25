import type { ReactElement } from "react";
import { render, type RenderResult } from "@testing-library/react";
import { NextIntlClientProvider } from "next-intl";
import { Locale } from "@/context/shared/i18n/domain/Locale";
import { CATALOGUES } from "@/context/shared/i18n/infrastructure/catalogues";

/**
 * Renders under the provider the root layout mounts, with the REAL catalogue of the locale. A copy
 * assertion therefore still reads the sentence a person is shown: rewording a catalogue entry reds the
 * test that quotes it, which a translator stub echoing keys would never do.
 */
export function renderWithIntl(ui: ReactElement, locale: Locale = Locale.EN): RenderResult {
  return render(
    <NextIntlClientProvider locale={locale} messages={CATALOGUES[locale]} timeZone="UTC">
      {ui}
    </NextIntlClientProvider>,
  );
}
