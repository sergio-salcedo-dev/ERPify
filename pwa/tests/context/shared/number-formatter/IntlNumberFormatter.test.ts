import { describe, expect, it } from "vitest";
import { Locale } from "@/context/shared/i18n/domain/Locale";
import { BANK_ACCOUNT_CURRENCIES } from "@/context/backoffice/bankaccount/domain/BankAccount";
import {
  CURRENCY_DECIMALS,
  type Currency,
} from "@/context/shared/number-formatter/domain/Currency";
import type { NumberFormatter } from "@/context/shared/number-formatter/domain/NumberFormatter";
import { IntlNumberFormatter } from "@/context/shared/number-formatter/infrastructure/IntlNumberFormatter";

const en: NumberFormatter = new IntlNumberFormatter(Locale.EN);
const es: NumberFormatter = new IntlNumberFormatter(Locale.ES);

/** Spanish sets a no-break space before the unit, so a figure never parts from it at a line end. */
const NBSP = "\u00a0";

describe("IntlNumberFormatter", () => {
  it.each([
    [999, "999", "999"],
    [1234, "1,234", "1.234"],
    [1234567.891, "1,234,567.891", "1.234.567,891"],
    [-1234.5, "-1,234.5", "-1.234,5"],
    [0, "0", "0"],
  ])("writes the number %d in each language", (value, english, spanish) => {
    expect(en.formatNumber(value)).toBe(english);
    expect(es.formatNumber(value)).toBe(spanish);
  });

  it("fixes the decimals when it is told how many", () => {
    expect(en.formatNumber(1.04, 1)).toBe("1.0");
    expect(es.formatNumber(1.04, 1)).toBe("1,0");
    expect(es.formatNumber(9.96, 0)).toBe("10");
  });

  it("groups a four-digit amount in Spanish too, so a column of figures lines up", () => {
    expect(en.formatMoney(1234.56, "EUR")).toBe("€1,234.56");
    expect(es.formatMoney(1234.56, "EUR")).toBe(`1.234,56${NBSP}€`);
  });

  it("writes the cents of an amount that has none", () => {
    expect(en.formatMoney(1234.5, "EUR")).toBe("€1,234.50");
    expect(es.formatMoney(1234, "EUR")).toBe(`1.234,00${NBSP}€`);
  });

  it("knows every currency an account can be held in", () => {
    // The assignment is the assertion: a currency missing from the closed set does not compile.
    const held: readonly Currency[] = BANK_ACCOUNT_CURRENCIES;
    expect(Object.keys(CURRENCY_DECIMALS)).toEqual(expect.arrayContaining([...held]));
  });

  it("writes no minus sign on what rounds to zero, and keeps it on what does not", () => {
    expect(en.formatMoney(-0.004, "EUR")).toBe("€0.00");
    expect(es.formatMoney(-0.004, "EUR")).toBe(`0,00${NBSP}€`);
    expect(es.formatMoney(-0.4, "EUR")).toBe(`-0,40${NBSP}€`);
    expect(en.formatNumber(-0)).toBe("0");
    expect(es.formatPercentage(-0.001)).toBe(`0${NBSP}%`);
  });

  it("writes a negative amount and one a double cannot hold", () => {
    expect(en.formatMoney(-50, "EUR")).toBe("-€50.00");
    expect(es.formatMoney(-50, "EUR")).toBe(`-50,00${NBSP}€`);
    expect(es.formatMoney("9007199254740993.01", "EUR")).toBe(`9.007.199.254.740.993,01${NBSP}€`);
  });

  it("writes a percentage given in points, keeping a decimal rate", () => {
    expect(en.formatPercentage(45)).toBe("45%");
    expect(es.formatPercentage(45)).toBe(`45${NBSP}%`);
    expect(es.formatPercentage(5.2)).toBe(`5,2${NBSP}%`);
    expect(en.formatPercentage(29)).toBe("29%");
  });

  it.each([
    [0.175, "0.18%", "0,18"],
    [1.005, "1.01%", "1,01"],
    [1e-7, "0%", "0"],
    [1e21, "1,000,000,000,000,000,000,000%", "1.000.000.000.000.000.000.000"],
  ])("rounds %d points in decimal, not in binary", (points, english, spanish) => {
    expect(en.formatPercentage(points)).toBe(english);
    expect(es.formatPercentage(points)).toBe(`${spanish}${NBSP}%`);
  });
});
