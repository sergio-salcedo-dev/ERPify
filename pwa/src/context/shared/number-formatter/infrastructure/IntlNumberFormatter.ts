import { FORMATTING_LOCALES } from "@/context/shared/i18n/domain/formattingLocale";
import type { Locale } from "@/context/shared/i18n/domain/Locale";
import { CURRENCY_DECIMALS, type Currency } from "../domain/Currency";
import type { DecimalAmount, NumberFormatter } from "../domain/NumberFormatter";

/**
 * A hundredth of a number, as decimal text. Dividing would round in binary first: 0.175 points would be
 * written 0.17 % instead of 0.18 %.
 */
function hundredthOf(points: number): DecimalAmount {
  if (!Number.isFinite(points)) return points;
  const [digits, exponent = "0"] = String(points).split("e");
  return `${Number(digits)}e${Number(exponent) - 2}` as DecimalAmount;
}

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

  public formatMoney(amount: DecimalAmount, currency: Currency): string {
    const decimals = CURRENCY_DECIMALS[currency];
    return this.formatter({
      style: "currency",
      currency,
      minimumFractionDigits: decimals,
      maximumFractionDigits: decimals,
    }).format(amount);
  }

  public formatPercentage(points: number): string {
    return this.percentage.format(hundredthOf(points));
  }

  private formatter(options: Intl.NumberFormatOptions): Intl.NumberFormat {
    // "always" because Spanish leaves four-digit numbers ungrouped by default.
    return new Intl.NumberFormat(FORMATTING_LOCALES[this.locale], {
      ...options,
      useGrouping: "always",
      signDisplay: "negative",
    });
  }
}
