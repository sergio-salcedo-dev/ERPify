import { useRef, useState } from "react";
import { act, fireEvent, render, screen } from "@testing-library/react";
import { describe, expect, it } from "vitest";
import { useFocusFallback } from "@/context/shared/keyboard/application/useFocusFallback";

/** A toolbar that leaves when its select goes back to the default, beside rows that are being replaced. */
function List() {
  const containerRef = useRef<HTMLDivElement>(null);
  const { hold, release } = useFocusFallback(containerRef);
  const [hasToolbar, setHasToolbar] = useState(true);
  return (
    <div ref={containerRef} tabIndex={-1} data-testid="list">
      <button type="button" onClick={hold}>
        hold
      </button>
      <button type="button" onClick={release}>
        release
      </button>
      {hasToolbar ? <input aria-label="sort" onChange={() => setHasToolbar(false)} /> : null}
    </div>
  );
}

function leaveToolbar(): void {
  act(() => screen.getByLabelText("sort").focus());
  fireEvent.change(screen.getByLabelText("sort"), { target: { value: "default" } });
}

describe("useFocusFallback", () => {
  it("catches the focus of a control reached after the hold, when that control leaves", () => {
    render(<List />);
    fireEvent.click(screen.getByText("hold"));

    leaveToolbar();

    expect(screen.getByTestId("list")).toHaveFocus();
  });

  it("does not catch it once it was released", () => {
    render(<List />);
    fireEvent.click(screen.getByText("hold"));
    fireEvent.click(screen.getByText("release"));

    leaveToolbar();

    expect(document.body).toHaveFocus();
  });
});
