import { describe, expect, it, vi } from "vitest";
import { fireEvent, render, screen } from "@testing-library/react";
import { TouchTarget } from "@/components/erpify/TouchTarget";
import { DataTable, SelectionMode } from "@/components/erpify/DataTable";
import { renderWithIntl } from "../../_intl";

function targetOf(control: HTMLElement): HTMLElement {
  const target = control.closest<HTMLElement>(".touch-target");
  if (target === null) throw new Error("the control has no touch target around it");
  return target;
}

describe("the area that ticks a small checkbox", () => {
  it("is 44px on coarse pointers, takes no more room, and ticks it once", () => {
    const onChange = vi.fn();
    render(
      <TouchTarget>
        <input type="checkbox" aria-label="Select" checked={false} onChange={onChange} />
      </TouchTarget>,
    );
    const target = targetOf(screen.getByRole("checkbox", { name: "Select" }));
    expect(target).toHaveClass("any-pointer-coarse:size-11", "any-pointer-coarse:-m-3.5");

    fireEvent.click(target);

    expect(onChange).toHaveBeenCalledTimes(1);
  });

  it("selects a row of a table without opening it", () => {
    const onRowActivate = vi.fn();
    const onSelectionChange = vi.fn();
    renderWithIntl(
      <DataTable<{ id: string }>
        columns={[{ id: "name", header: "Name", cell: (row) => row.id }]}
        caption="Rows"
        data={[{ id: "r1" }]}
        rowKey={(row) => row.id}
        onRowActivate={onRowActivate}
        selection={{
          mode: SelectionMode.MULTI,
          selected: new Set<string>(),
          onChange: onSelectionChange,
        }}
      />,
    );

    for (const checkbox of screen.getAllByRole("checkbox")) {
      onSelectionChange.mockClear();
      fireEvent.click(targetOf(checkbox));
      expect(onSelectionChange).toHaveBeenCalledTimes(1);
    }
    expect(onRowActivate).not.toHaveBeenCalled();
  });

  it("does not reach into the row above or below it", () => {
    renderWithIntl(
      <DataTable<{ id: string }>
        columns={[{ id: "name", header: "Name", cell: (row) => row.id }]}
        caption="Rows"
        data={[{ id: "r1" }]}
        rowKey={(row) => row.id}
        rowTestId={(row) => row.id}
        density="compact"
      />,
    );

    expect(screen.getByTestId("r1")).toHaveClass("h-9", "any-pointer-coarse:h-11");
  });
});
