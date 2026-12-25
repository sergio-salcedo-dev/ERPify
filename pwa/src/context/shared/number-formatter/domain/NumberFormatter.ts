/** An amount as a number, or as the decimal text of one when a double could not hold it exactly. */
export type DecimalAmount = number | `${number}`;

/**
 * Domain port for writing numbers a person reads. Values a machine reads — an input's value, a URL, a
 * request body, an exported file — never go through it.
 *
 * Thousands are always grouped, four-digit numbers included: figures are compared down a column, where
 * `1234,50` over `12.345,00` misreads.
 */
export interface NumberFormatter {
  /**
   * A plain number, rounded to at most three decimals; `fractionDigits` fixes how many are written
   * instead.
   */
  formatNumber(value: number, fractionDigits?: number): string;

  /**
   * An amount in the currency it is held in, an ISO 4217 code that travels with the amount. The language
   * decides how the amount is written, never which currency it is or how many decimals that currency has.
   */
  formatMoney(amount: DecimalAmount, currency: string): string;

  /** A percentage given in points (`21` is 21 %), rounded to at most two decimals. */
  formatPercentage(points: number): string;
}
