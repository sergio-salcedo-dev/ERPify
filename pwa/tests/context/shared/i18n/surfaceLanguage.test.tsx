import { createPortal } from "react-dom";
import { renderToString } from "react-dom/server";
import { screen } from "@testing-library/react";
import { NextIntlClientProvider } from "next-intl";
import { describe, expect, it } from "vitest";
import { formatByteSize } from "@/app/backoffice/bank-accounts/[id]/_components/BankAccountEvidenceSection";
import DevToolsLayout from "@/app/backoffice/dev-tools/layout";
import { DateField } from "@/components/erpify";
import { useDateTimeProvider } from "@/context/shared/date-time-provider/infrastructure/useDateTimeProvider";
import { Locale } from "@/context/shared/i18n/domain/Locale";
import { SurfaceLanguage } from "@/context/shared/i18n/infrastructure/ui/SurfaceLanguage";
import { Percentage } from "@/context/shared/number-formatter/infrastructure/ui/Percentage";
import { IntlNumberFormatter } from "@/context/shared/number-formatter/infrastructure/IntlNumberFormatter";
import { useNumberFormatter } from "@/context/shared/number-formatter/infrastructure/useNumberFormatter";
import { renderWithIntl } from "../../../_intl";

const ISO = new Date(2026, 11, 24, 12).toISOString();
const NBSP = "\u00a0";

function Figures() {
  const dates = useDateTimeProvider();
  const numbers = useNumberFormatter();
  return (
    <p data-testid="figures">
      {dates.formatIsoToLongDate(ISO)} | {numbers.formatNumber(1234.5)}
    </p>
  );
}

const ENGLISH = "24 December 2026 | 1,234.5";
const SPANISH = "24 de diciembre de 2026 | 1.234,5";

describe("the language of a surface decides how its dates and numbers read", () => {
  it.each([
    [Locale.EN, ENGLISH],
    [Locale.ES, SPANISH],
  ])("follows the reader (%s) where nothing declares otherwise", (reader, expected) => {
    renderWithIntl(<Figures />, reader);
    expect(screen.getByTestId("figures").textContent).toBe(expected);
  });

  it("writes English inside an English surface, for a Spanish reader", () => {
    renderWithIntl(
      <SurfaceLanguage lang="en">
        <Figures />
      </SurfaceLanguage>,
      Locale.ES,
    );
    expect(screen.getByTestId("figures").textContent).toBe(ENGLISH);
    expect(screen.getByTestId("figures").closest("[lang]")).toHaveAttribute("lang", "en");
  });

  it("writes English on a page whose layout is still English, for a Spanish reader", () => {
    renderWithIntl(
      <DevToolsLayout>
        <Figures />
      </DevToolsLayout>,
      Locale.ES,
    );
    expect(screen.getByTestId("figures").textContent).toBe(ENGLISH);
  });

  it("writes a file size with the decimal mark of the language", () => {
    const written = (locale: Locale) => formatByteSize(1536, new IntlNumberFormatter(locale));
    expect(written(Locale.EN)).toBe("1.5 KB");
    expect(written(Locale.ES)).toBe("1,5 KB");
  });

  it.each([
    [1023, "1,023 B"],
    [1024, "1.0 KB"],
    [10_239, "10 KB"],
    [1_048_063, "1,023 KB"],
    [1_048_575, "1.0 MB"],
    [1_073_741_823, "1.0 GB"],
  ])("writes %d bytes in the unit its rounded value belongs to", (bytes, written) => {
    expect(formatByteSize(bytes, new IntlNumberFormatter(Locale.EN))).toBe(written);
  });

  it("does so in what the surface opens outside its element", () => {
    renderWithIntl(
      <SurfaceLanguage lang="en">{createPortal(<Figures />, document.body)}</SurfaceLanguage>,
      Locale.ES,
    );
    expect(screen.getByTestId("figures").textContent).toBe(ENGLISH);
  });

  it("declares on the element it is asked to be, and hands it the rest", () => {
    renderWithIntl(
      <SurfaceLanguage as="section" lang="en" aria-label="Part" className="part">
        Hi
      </SurfaceLanguage>,
      Locale.ES,
    );
    const part = screen.getByRole("region", { name: "Part" });
    expect(part).toHaveAttribute("lang", "en");
    expect(part).toHaveClass("part");
  });

  it("answers on the server in the same language", () => {
    const html = renderToString(
      <NextIntlClientProvider locale={Locale.ES} messages={{}} timeZone="UTC">
        <Percentage points={45} />
        <SurfaceLanguage lang="en">
          <Percentage points={45} />
        </SurfaceLanguage>
      </NextIntlClientProvider>,
    );
    expect(html).toBe(`45${NBSP}%<div lang="en">45%</div>`);
  });

  it("names the typed date format by the initials of the surface's language", () => {
    renderWithIntl(
      <>
        <DateField name="de" label="Desde" value="" onChange={() => undefined} testId="es" />
        <SurfaceLanguage lang="en">
          <DateField name="from" label="From" value="" onChange={() => undefined} testId="en" />
        </SurfaceLanguage>
      </>,
      Locale.ES,
    );
    expect(screen.getByTestId("es")).toHaveAttribute("placeholder", "dd/mm/aaaa");
    expect(screen.getByTestId("es")).toHaveAttribute("title", "dd/mm/aaaa (15/04/2026)");
    expect(screen.getByText("Desde (dd/mm/aaaa)")).toBeInTheDocument();
    expect(screen.getByTestId("en")).toHaveAttribute("placeholder", "dd/mm/yyyy");
    expect(screen.getByText("From (dd/mm/yyyy)")).toBeInTheDocument();
  });
});
