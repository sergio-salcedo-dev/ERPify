import type { Currency } from "./Currency";

/** An amount as a number, or as the decimal text of one when a double could not hold it exactly. */
export type DecimalAmount = number | `${number}`;

/**
 * Domain port for writing numbers a person reads. Values a machine reads — an input's value, a URL, a
 * request body, an exported file — never go through it.
 *
 * Thousands are always grouped, four-digit numbers included: figures are compared down a column, where
 * `1234,50` over `12.345,00` misreads. An amount that rounds to zero carries no minus sign.
 */
export interface NumberFormatter {
  /**
   * A plain number, rounded to at most three decimals; `fractionDigits` fixes how many are written
   * instead.
   */
  formatNumber(value: number, fractionDigits?: number): string;

  /**
   * An amount in the currency it is held in, which travels with the amount. The language decides how the
   * amount is written, never which currency it is or how many decimals it has.
   *
   * A code read from outside is parsed against the closed set where it enters; there is no fallback for an
   * unknown one here.
   */
  formatMoney(amount: DecimalAmount, currency: Currency): string;

  /** A percentage given in points (`21` is 21 %), rounded to at most two decimals. */
  formatPercentage(points: number): string;
}
