import { describe, expect, it, vi } from "vitest";
import { screen, within } from "@testing-library/react";
import DocsFlowPage from "@/app/backoffice/docs/flow/page";
import { flows } from "@/app/backoffice/docs/flow/_lib/flows";
import { renderServerWithIntl } from "../../../../_intl";

vi.mock("next-intl/server", () => import("../../../../_intlServer"));

describe("DocsFlowPage legend", () => {
  /**
   * Each legend entry is a rule followed by its label, and the gap between them belongs to the flex
   * container. A text space there would double it, so the label's `textContent` must carry none —
   * `toHaveTextContent` normalises whitespace and cannot see that.
   */
  it.each(["Your request's path (there and back)", "In the background (asynchronous)"])(
    "separates %s from its rule by layout, never by a text space",
    async (label) => {
      await renderServerWithIntl(<DocsFlowPage />);

      const labels = screen.getAllByText(label);

      expect(labels.length).toBeGreaterThan(0);
      labels.forEach((node) => expect(node.textContent).toBe(label));
    },
  );
});

describe("DocsFlowPage step strip", () => {
  /** A strip that scrolls sideways hides its last steps behind an edge nothing marks. */
  it("wraps its steps onto more lines instead of scrolling them out of sight", async () => {
    await renderServerWithIntl(<DocsFlowPage />);

    expect(flows.length).toBeGreaterThan(0);
    flows.forEach((flow) => {
      const strip = screen.getByTestId(`docs-flow__map-${flow.id}`);
      expect(strip.className).not.toMatch(/\boverflow-/);
      expect(within(strip).getByRole("list")).toHaveClass("flex-wrap");
      expect(within(strip).getAllByRole("link")).toHaveLength(flow.steps.length);
    });
  });
});
