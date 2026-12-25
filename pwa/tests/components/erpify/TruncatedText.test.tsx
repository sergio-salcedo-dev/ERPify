import { afterEach, describe, expect, it } from "vitest";
import { fireEvent, screen } from "@testing-library/react";
import { renderWithIntl } from "../../_intl";
import { TruncatedText } from "@/components/erpify/TruncatedText";
import { TooltipProvider } from "@/components/ui/tooltip";

const LONG = "Construcciones y Promociones del Mediterráneo Oriental, Sociedad Anónima";

function forceTruncation(): void {
  // jsdom has no layout: emulate a span whose content overflows its box.
  Object.defineProperty(HTMLElement.prototype, "scrollWidth", {
    configurable: true,
    get: () => 200,
  });
  Object.defineProperty(HTMLElement.prototype, "clientWidth", {
    configurable: true,
    get: () => 100,
  });
}

function resetDimensions(): void {
  Reflect.deleteProperty(HTMLElement.prototype, "scrollWidth");
  Reflect.deleteProperty(HTMLElement.prototype, "clientWidth");
}

afterEach(resetDimensions);

describe("TruncatedText", () => {
  it("renders a plain span (no tooltip) when the text is not truncated", () => {
    renderWithIntl(
      <TooltipProvider>
        <TruncatedText value={LONG} testId="tt" />
      </TooltipProvider>,
    );
    const span = screen.getByTestId("tt");
    expect(span).toHaveTextContent(LONG);
    expect(span).toHaveClass("truncate");
    expect(span).not.toHaveAttribute("title");
  });

  it("opens the full-value tooltip when the enclosing row receives keyboard focus, and Esc dismisses it", () => {
    forceTruncation();
    renderWithIntl(
      <TooltipProvider>
        <table>
          <thead>
            <tr>
              <th scope="col">Name</th>
            </tr>
          </thead>
          <tbody>
            <tr tabIndex={0} data-testid="row">
              <td>
                <TruncatedText value={LONG} testId="tt" />
              </td>
            </tr>
          </tbody>
        </table>
      </TooltipProvider>,
    );
    const row = screen.getByTestId("row");

    fireEvent.focusIn(row, { target: row });
    expect(screen.getAllByText(LONG).length).toBeGreaterThan(1);

    fireEvent.keyDown(row, { key: "Escape" });
    expect(screen.getAllByText(LONG)).toHaveLength(1);
  });

  it("repeats the text's own language on the tooltip, which mounts outside the text", () => {
    forceTruncation();
    renderWithIntl(
      <TooltipProvider>
        <div data-testid="row" tabIndex={-1}>
          <TruncatedText value={LONG} lang="es" focusScopeSelector="div" />
        </div>
      </TooltipProvider>,
    );
    const row = screen.getByTestId("row");
    fireEvent.focusIn(row, { target: row });

    const spoken = screen.getAllByText(LONG);
    expect(spoken.length).toBeGreaterThan(1);
    for (const element of spoken) expect(element.closest("[lang]")).toHaveAttribute("lang", "es");
  });

  it("never adds a tab stop to the truncated span (the row is the only stop)", () => {
    forceTruncation();
    renderWithIntl(
      <TooltipProvider>
        <table>
          <thead>
            <tr>
              <th scope="col">Name</th>
            </tr>
          </thead>
          <tbody>
            <tr tabIndex={0}>
              <td>
                <TruncatedText value={LONG} testId="tt" />
              </td>
            </tr>
          </tbody>
        </table>
      </TooltipProvider>,
    );
    expect(screen.getByTestId("tt")).not.toHaveAttribute("tabindex");
  });
});
