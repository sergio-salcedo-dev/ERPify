import { FORMATTING_LOCALES } from "@/context/shared/i18n/domain/formattingLocale";
import type { Locale } from "@/context/shared/i18n/domain/Locale";
import type { DecimalAmount, NumberFormatter } from "../domain/NumberFormatter";

/** `Intl.NumberFormat`-backed adapter for {@link NumberFormatter}, one per language. */
export class IntlNumberFormatter implements NumberFormatter {
  private readonly percentage: Intl.NumberFormat;

  public constructor(private readonly locale: Locale) {
    this.percentage = this.formatter({ style: "percent", maximumFractionDigits: 2 });
  }

  public formatNumber(value: number, fractionDigits?: number): string {
    return this.formatter({
      minimumFractionDigits: fractionDigits,
      maximumFractionDigits: fractionDigits,
    }).format(value);
  }

  public formatMoney(amount: DecimalAmount, currency: string): string {
    return this.formatter({ style: "currency", currency }).format(amount);
  }

  public formatPercentage(points: number): string {
    return this.percentage.format(points / 100);
  }

  private formatter(options: Intl.NumberFormatOptions): Intl.NumberFormat {
    // "always" because Spanish leaves four-digit numbers ungrouped by default.
    return new Intl.NumberFormat(FORMATTING_LOCALES[this.locale], {
      ...options,
      useGrouping: "always",
    });
  }
}
