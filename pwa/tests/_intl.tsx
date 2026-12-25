import type { ReactElement, ReactNode } from "react";
import { renderToString } from "react-dom/server";
import { prerender } from "react-dom/static";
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

/** The English provider on its own, for a test that composes its own wrapper around it. */
export const IntlEnglish = intlWrapper(Locale.EN);

/**
 * Renders under the provider the root layout mounts, with the REAL catalogue of the locale. A copy
 * assertion therefore still reads the sentence a person is shown: rewording a catalogue entry reds the
 * test that quotes it, which a translator stub echoing keys would never do.
 */
export function renderWithIntl(ui: ReactElement, locale: Locale = Locale.EN): RenderResult {
  return render(ui, { wrapper: intlWrapper(locale) });
}

/** The markup the server ships under the same provider, before any script runs. */
export function renderToStringWithIntl(ui: ReactElement, locale: Locale = Locale.EN): string {
  const Wrapper = intlWrapper(locale);
  return renderToString(<Wrapper>{ui}</Wrapper>);
}

/**
 * Puts on the page the finished markup of a Server Component, which may await what it renders: the client
 * renderer takes no async component. Only `next-intl/server` has to be mounted from `_intlServer`, speaking
 * the same locale.
 */
export async function renderServerWithIntl(
  ui: ReactElement,
  locale: Locale = Locale.EN,
): Promise<void> {
  const Wrapper = intlWrapper(locale);
  const { prelude } = await prerender(<Wrapper>{ui}</Wrapper>);
  document.body.innerHTML = await new Response(prelude).text();
}

/** The same provider for a hook that reads copy. */
export function renderHookWithIntl<Result>(
  hook: () => Result,
  locale: Locale = Locale.EN,
): RenderHookResult<Result, unknown> {
  return renderHook(hook, { wrapper: intlWrapper(locale) });
}
