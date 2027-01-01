import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { useState } from "react";
import { act, fireEvent, screen } from "@testing-library/react";
import { renderWithIntl } from "../../../../../_intl";
import { AuditFilterBar } from "@/context/backoffice/audit/infrastructure/ui/AuditFilterBar";
import { EMPTY_AUDIT_FILTER, type AuditFilter } from "@/app/backoffice/audit/_lib/auditFilter";

function renderBar(filterPatch: Partial<AuditFilter> = {}) {
  const onPatch = vi.fn();
  const onReset = vi.fn();
  renderWithIntl(
    <AuditFilterBar
      filter={{ ...EMPTY_AUDIT_FILTER, ...filterPatch }}
      onPatch={onPatch}
      onReset={onReset}
    />,
  );
  return { onPatch, onReset };
}

describe("AuditFilterBar", () => {
  afterEach(() => {
    vi.useRealTimers();
  });

  it("commits a level segment immediately", () => {
    const { onPatch } = renderBar();
    fireEvent.click(screen.getByTestId("audit-filter-bar__level-security"));
    expect(onPatch).toHaveBeenCalledWith({ level: "security" });
  });

  it("reflects the selected level via aria-checked on the radiogroup", () => {
    renderBar({ level: "security" });
    expect(screen.getByTestId("audit-filter-bar__level-security")).toHaveAttribute(
      "aria-checked",
      "true",
    );
    expect(screen.getByTestId("audit-filter-bar__level-all")).toHaveAttribute(
      "aria-checked",
      "false",
    );
  });

  it("is one stop for the Tab key: the chosen level, or the first one when the URL holds another", () => {
    renderBar({ level: "security" });
    const stops = screen.getAllByRole("radio").filter((radio) => radio.tabIndex === 0);
    expect(stops).toEqual([screen.getByTestId("audit-filter-bar__level-security")]);
  });

  it("keeps a Tab stop when the level is not one of the segments", () => {
    renderBar({ level: "nonsense" });
    expect(screen.getByTestId("audit-filter-bar__level-all")).toHaveAttribute("tabindex", "0");
  });

  it.each([
    ["ArrowRight", 1],
    ["ArrowDown", 1],
    ["ArrowLeft", -1],
    ["ArrowUp", -1],
    ["Home", 0],
    ["End", -1],
  ])("moves the focus and the choice with %s, past either end", (key, target) => {
    vi.useFakeTimers();
    const { onPatch } = renderBar();
    const radios = screen.getAllByRole("radio");
    radios[0].focus();

    fireEvent.keyDown(radios[0], { key });

    const reached = radios.at(target);
    expect(reached).toHaveFocus();
    act(() => vi.advanceTimersByTime(300));
    if (target === 0) expect(onPatch).not.toHaveBeenCalled();
    else
      expect(onPatch).toHaveBeenCalledWith({
        level: reached?.dataset.testid?.replace("audit-filter-bar__level-", ""),
      });
  });

  describe("when the arrows come faster than the URL", () => {
    beforeEach(() => {
      vi.useFakeTimers();
    });

    /** Presses the key on whichever level has the focus, as a browser does. */
    const press = (key: string): void => {
      fireEvent.keyDown(document.activeElement ?? document.body, { key });
    };
    const level = (name: string): HTMLElement =>
      screen.getByTestId(`audit-filter-bar__level-${name}`);

    it("filters once, by the level the focus stopped on", () => {
      const { onPatch } = renderBar();
      level("all").focus();

      press("ArrowRight");
      press("ArrowRight");
      const [, , third] = screen.getAllByRole("radio");
      expect(third).toHaveFocus();
      expect(onPatch).not.toHaveBeenCalled();

      act(() => vi.advanceTimersByTime(300));
      expect(onPatch.mock.calls).toEqual([
        [{ level: third.dataset.testid?.replace("audit-filter-bar__level-", "") }],
      ]);
    });

    it("asks for nothing when the focus comes back to the level in force", () => {
      const { onPatch } = renderBar();
      level("all").focus();

      press("ArrowRight");
      press("ArrowLeft");
      act(() => vi.advanceTimersByTime(300));

      expect(onPatch).not.toHaveBeenCalled();
    });

    it("drops the level on its way when another one is clicked", () => {
      const { onPatch } = renderBar();
      level("all").focus();

      press("ArrowRight");
      fireEvent.click(level("change"));
      act(() => vi.advanceTimersByTime(300));

      expect(onPatch.mock.calls).toEqual([[{ level: "change" }]]);
    });

    it("drops the level on its way when the filters are cleared", () => {
      const { onPatch, onReset } = renderBar({ level: "security" });
      level("security").focus();

      press("ArrowRight");
      fireEvent.click(screen.getByTestId("audit-filter-bar__reset"));
      act(() => vi.advanceTimersByTime(300));

      expect(onReset).toHaveBeenCalledTimes(1);
      expect(onPatch).not.toHaveBeenCalled();
    });
  });

  it("leaves other keys, and an arrow with a modifier, to the browser", () => {
    const { onPatch } = renderBar();
    const [first] = screen.getAllByRole("radio");

    expect(fireEvent.keyDown(first, { key: "a" })).toBe(true);
    expect(fireEvent.keyDown(first, { key: "ArrowLeft", altKey: true })).toBe(true);
    expect(onPatch).not.toHaveBeenCalled();
  });

  it("shows the panel badge counting only panel-hosted filters", () => {
    renderBar({ actorType: "user", action: "BANK" });
    expect(screen.getByTestId("audit-filter-bar__count")).toHaveTextContent("2");
  });

  it("offers Clear filters only when a filter is active, and fires onReset", () => {
    const { onReset } = renderBar({ level: "activity" });
    fireEvent.click(screen.getByTestId("audit-filter-bar__reset"));
    expect(onReset).toHaveBeenCalledTimes(1);
  });

  it("hides Clear filters when no filter is active", () => {
    renderBar();
    expect(screen.queryByTestId("audit-filter-bar__reset")).toBeNull();
  });

  it("toggles the advanced panel open", () => {
    renderBar();
    const toggle = screen.getByTestId("audit-filter-bar__toggle");
    expect(toggle).toHaveAttribute("aria-expanded", "false");
    fireEvent.click(toggle);
    expect(toggle).toHaveAttribute("aria-expanded", "true");
  });

  it.each([
    ["actorId", "audit-filter-bar__actor-id"],
    ["resourceId", "audit-filter-bar__resource-id"],
  ] as const)("says that an incomplete %s is not filtering", (axis, testId) => {
    renderBar({ [axis]: "019f0691-2aeb" });

    const input = screen.getByTestId(testId);
    expect(input).toHaveAccessibleDescription("Not applied: enter a complete ID.");
    expect(input).toHaveAttribute("aria-invalid", "true");
  });

  it("keeps the reason while the field is visited, and drops it while it is being typed in", () => {
    renderBar({ actorId: "019f0691-2aeb" });
    const input = screen.getByTestId("audit-filter-bar__actor-id");

    fireEvent.focus(input);
    expect(input).toHaveAccessibleDescription("Not applied: enter a complete ID.");

    fireEvent.change(input, { target: { value: "019f0691-2aeb-7" } });
    expect(input).not.toHaveAttribute("aria-invalid");

    fireEvent.blur(input);
    expect(input).toHaveAttribute("aria-invalid", "true");
  });

  it("opens the panel over an incomplete id, and does not count it as a filter", () => {
    renderBar({ actorId: "019f0691-2aeb" });

    const toggle = screen.getByTestId("audit-filter-bar__toggle");
    expect(toggle).toHaveAttribute("aria-expanded", "true");
    expect(toggle).toHaveAccessibleName("Filters");
    expect(screen.queryByTestId("audit-filter-bar__count")).toBeNull();
    expect(screen.getByTestId("audit-filter-bar__reset")).toBeInTheDocument();
  });

  it.each([
    ["reset", { level: "security" }],
    ["correlation-clear", { correlationId: "019f0691-2aeb-7377-ba2d-1c9666c9ab90" }],
  ] as const)("keeps the focus in the bar when %s takes its own button away", (control, patch) => {
    function Bar() {
      const [filter, setFilter] = useState<AuditFilter>({ ...EMPTY_AUDIT_FILTER, ...patch });
      return (
        <AuditFilterBar
          filter={filter}
          onPatch={(next) => setFilter({ ...filter, ...next })}
          onReset={() => setFilter(EMPTY_AUDIT_FILTER)}
        />
      );
    }
    renderWithIntl(<Bar />);
    const button = screen.getByTestId(`audit-filter-bar__${control}`);
    button.focus();
    fireEvent.click(button);

    expect(button).not.toBeInTheDocument();
    expect(screen.getByTestId("audit-filter-bar")).toHaveFocus();
  });

  it("waits for the URL to take the button away, and leaves the focus alone from then on", () => {
    const bar = (level: AuditFilter["level"]) => (
      <AuditFilterBar
        filter={{ ...EMPTY_AUDIT_FILTER, level }}
        onPatch={vi.fn()}
        onReset={vi.fn()}
      />
    );
    const { rerender } = renderWithIntl(bar("security"));
    const reset = (): HTMLElement => screen.getByTestId("audit-filter-bar__reset");
    reset().focus();
    fireEvent.click(reset());
    expect(reset()).toHaveFocus();

    rerender(bar(EMPTY_AUDIT_FILTER.level));
    expect(screen.getByTestId("audit-filter-bar")).toHaveFocus();

    // The browser goes back and forth: nobody asked this bar for anything.
    rerender(bar("security"));
    reset().focus();
    rerender(bar(EMPTY_AUDIT_FILTER.level));
    expect(document.body).toHaveFocus();
  });

  it("says nothing about a complete id", () => {
    renderBar({ actorId: "019f0427-61f7-71d6-ae8f-b91d41227c29" });
    expect(screen.getByTestId("audit-filter-bar__actor-id")).not.toHaveAttribute("aria-invalid");
  });

  it.each([
    ["from", "audit-filter-bar__from"],
    ["to", "audit-filter-bar__to"],
  ] as const)("says that a %s date that does not exist is not filtering", (axis, testId) => {
    renderBar({ [axis]: "31/02/2026" });
    expect(screen.getByTestId(testId)).toHaveAccessibleDescription(
      "Not applied: enter a valid date.",
    );
  });

  it("says why a range that ends before it starts finds nothing", () => {
    renderBar({ from: "10/03/2026", to: "01/03/2026" });
    expect(screen.getByTestId("audit-filter-bar__to")).toHaveAccessibleDescription(
      "This date is before the start of the range.",
    );
    expect(screen.getByTestId("audit-filter-bar__from")).not.toHaveAttribute("aria-invalid");
  });

  it("accepts a range of a single day", () => {
    renderBar({ from: "10/03/2026", to: "10/03/2026" });
    expect(screen.getByTestId("audit-filter-bar__to")).not.toHaveAttribute("aria-invalid");
  });

  it("commits actor type immediately on select", () => {
    const { onPatch } = renderBar();
    fireEvent.change(screen.getByTestId("audit-filter-bar__actor-type"), {
      target: { value: "api_key" },
    });
    expect(onPatch).toHaveBeenCalledWith({ actorType: "api_key" });
  });

  it("names the active correlation on screen and offers to clear just that axis", () => {
    // The row pivot is the only entry point for this axis — there is no panel control — so without
    // this the list filters with nothing on screen saying what filtered it.
    const { onPatch, onReset } = renderBar({
      correlationId: "019f0691-2aeb-7377-ba2d-1c9666c9ab90",
    });

    expect(screen.getByTestId("audit-filter-bar__correlation")).toBeInTheDocument();
    expect(screen.getByText(/1c9666c9ab90$/)).toBeInTheDocument();

    fireEvent.click(screen.getByTestId("audit-filter-bar__correlation-clear"));
    expect(onPatch).toHaveBeenCalledWith({ correlationId: "" });
    expect(onReset).not.toHaveBeenCalled();
  });

  it("hides the correlation chip when the axis is empty", () => {
    renderBar();
    expect(screen.queryByTestId("audit-filter-bar__correlation")).toBeNull();
  });

  it("announces that filtering is active for an axis the panel count cannot see", () => {
    // `countPanelFilters` deliberately excludes `correlationId`, so the badge stays 0 here. A label
    // tied to that count alone announced a filtered list as a plain "Filters".
    renderBar({ correlationId: "019f0691-2aeb-7377-ba2d-1c9666c9ab90" });
    expect(screen.getByTestId("audit-filter-bar__toggle")).toHaveAttribute(
      "aria-label",
      "Filters, active",
    );
    expect(screen.queryByTestId("audit-filter-bar__count")).toBeNull();
  });

  it("keeps the panel count in the label when the panel itself holds the filters", () => {
    renderBar({ actorType: "api_key" });
    expect(screen.getByTestId("audit-filter-bar__toggle")).toHaveAttribute(
      "aria-label",
      "Filters, 1 active",
    );
  });

  it("grows its toolbar controls to a 44px touch target whenever a coarse pointer is present", () => {
    renderBar();

    expect(screen.getByTestId("audit-filter-bar__toggle")).toHaveClass(
      "any-pointer-coarse:min-h-11",
    );
  });

  it("Clear filters wins over a typed action whose debounce elapsed just before the click", () => {
    vi.useFakeTimers();
    try {
      const { onPatch } = renderBar({ level: "security" });
      fireEvent.change(screen.getByTestId("audit-filter-bar__action"), {
        target: { value: "BANK" },
      });

      act(() => {
        vi.advanceTimersByTime(300);
        fireEvent.click(screen.getByTestId("audit-filter-bar__reset"));
      });

      expect(onPatch).not.toHaveBeenCalled();
    } finally {
      vi.useRealTimers();
    }
  });
});
