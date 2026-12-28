import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { screen } from "@testing-library/react";
import { RelativeDate } from "@/components/erpify";
import { Locale } from "@/context/shared/i18n/domain/Locale";
import { renderWithIntl } from "../../_intl";

const INSTANT = new Date(2026, 5, 1, 12, 0, 0);

describe("RelativeDate", () => {
  beforeEach(() => {
    vi.useFakeTimers({ now: new Date(INSTANT.getTime() + 20_000) });
  });
  afterEach(() => {
    vi.useRealTimers();
  });

  it("writes the short distance in the page's language on one line, with the exact instant one hover away", () => {
    renderWithIntl(<RelativeDate iso={INSTANT.toISOString()} testId="cell" />, Locale.ES);

    const cell = screen.getByTestId("cell");
    expect(cell).toHaveTextContent(/^ahora$/);
    expect(cell).toHaveClass("whitespace-nowrap");
    expect(cell).toHaveAttribute("title", "01/06/2026, 12:00:00");
  });
});
