import { useBackofficeMenu, type BackofficeMenu } from "@/app/backoffice/_lib/backofficeMenu";
import { Locale } from "@/context/shared/i18n/domain/Locale";
import { renderHookWithIntl } from "../../_intl";

/** The navigation model as the shell reads it, in the given language. */
export function menuIn(locale: Locale = Locale.EN): BackofficeMenu {
  const { result, unmount } = renderHookWithIntl(() => useBackofficeMenu(), locale);
  unmount();
  return result.current;
}
