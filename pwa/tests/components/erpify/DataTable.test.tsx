import { describe, expect, it, vi } from "vitest";
import { createPortal } from "react-dom";
import { fireEvent, screen } from "@testing-library/react";
import { renderWithIntl } from "../../_intl";
import { DataTable, type DataTableColumn } from "@/components/erpify/DataTable";

interface Bank {
  id: string;
  name: string;
  iban: string;
}

const banks: Bank[] = [
  { id: "1", name: "Acme Bank", iban: "AB00 0001" },
  { id: "2", name: "Beta Bank", iban: "BB00 0002" },
];

const columns: DataTableColumn<Bank>[] = [
  { id: "name", header: "Name", cell: (r) => r.name, sortable: true },
  { id: "iban", header: "IBAN", cell: (r) => r.iban, mono: true },
];

describe("DataTable", () => {
  it("renders columns and rows with the provided cells", () => {
    renderWithIntl(
      <DataTable columns={columns} data={banks} rowKey={(r) => r.id} caption="Banks" />,
    );
    expect(screen.getByText("Name")).toBeInTheDocument();
    expect(screen.getByText("IBAN")).toBeInTheDocument();
    expect(screen.getByText("Acme Bank")).toBeInTheDocument();
    expect(screen.getByText("BB00 0002")).toBeInTheDocument();
  });

  it("announces the caption for assistive tech", () => {
    renderWithIntl(
      <DataTable columns={columns} data={banks} rowKey={(r) => r.id} caption="Bank list" />,
    );
    expect(screen.getByRole("table", { name: "Bank list" })).toBeInTheDocument();
  });

  it("forwards `testId` to the wrapper and a unique `rowTestId` to each <tr>", () => {
    renderWithIntl(
      <DataTable
        columns={columns}
        data={banks}
        rowKey={(r) => r.id}
        caption="Banks"
        testId="banks-table__inner"
        rowTestId={(r) => `banks-table__row-${r.id}`}
      />,
    );
    expect(screen.getByTestId("banks-table__inner")).toBeInTheDocument();
    // Each row's testid is built from the backend entity id, so the rendered
    // DOM has exactly one `<tr>` per resource and Playwright strict locators
    // resolve to a single element.
    expect(screen.getByTestId("banks-table__row-1").tagName).toBe("TR");
    expect(screen.getByTestId("banks-table__row-2").tagName).toBe("TR");
    // No parallel `data-row-id` is emitted — the data-testid is the canonical
    // row identity.
    expect(screen.getByTestId("banks-table__row-1")).not.toHaveAttribute("data-row-id");
  });

  it("toggles aria-sort on sortable header click via onSortChange", () => {
    const onSortChange = vi.fn();
    renderWithIntl(
      <DataTable
        columns={columns}
        data={banks}
        rowKey={(r) => r.id}
        caption="Banks"
        onSortChange={onSortChange}
      />,
    );
    fireEvent.click(screen.getByRole("button", { name: /Name/ }));
    expect(onSortChange).toHaveBeenCalledWith({ columnId: "name", direction: "asc" });
  });

  it("cycles asc → desc → null on repeated sort clicks of the same column", () => {
    const onSortChange = vi.fn();
    const { rerender } = renderWithIntl(
      <DataTable
        columns={columns}
        data={banks}
        rowKey={(r) => r.id}
        caption="Banks"
        sort={{ columnId: "name", direction: "asc" }}
        onSortChange={onSortChange}
      />,
    );
    fireEvent.click(screen.getByRole("button", { name: /Name/ }));
    expect(onSortChange).toHaveBeenLastCalledWith({ columnId: "name", direction: "desc" });

    rerender(
      <DataTable
        columns={columns}
        data={banks}
        rowKey={(r) => r.id}
        caption="Banks"
        sort={{ columnId: "name", direction: "desc" }}
        onSortChange={onSortChange}
      />,
    );
    fireEvent.click(screen.getByRole("button", { name: /Name/ }));
    expect(onSortChange).toHaveBeenLastCalledWith(null);
  });

  it("renders the empty state when data is empty", () => {
    renderWithIntl(
      <DataTable
        columns={columns}
        data={[]}
        rowKey={(r) => r.id}
        caption="Empty"
        emptyState={<div data-testid="empty-slot">no banks</div>}
      />,
    );
    expect(screen.getByTestId("empty-slot")).toHaveTextContent("no banks");
  });

  it("invokes onRowActivate when a row is clicked", () => {
    const onRowActivate = vi.fn();
    renderWithIntl(
      <DataTable
        columns={columns}
        data={banks}
        rowKey={(r) => r.id}
        caption="Banks"
        onRowActivate={onRowActivate}
      />,
    );
    fireEvent.click(screen.getByText("Acme Bank"));
    expect(onRowActivate).toHaveBeenCalledWith(banks[0]);
  });

  it("does not activate the row when a click lands on an in-row control", () => {
    const onRowActivate = vi.fn();
    const withAction: DataTableColumn<Bank>[] = [
      ...columns,
      {
        id: "actions",
        header: "Actions",
        cell: (r) => (
          <button type="button" data-testid={`edit-${r.id}`}>
            Edit
          </button>
        ),
      },
    ];
    renderWithIntl(
      <DataTable
        columns={withAction}
        data={banks}
        rowKey={(r) => r.id}
        caption="Banks"
        onRowActivate={onRowActivate}
      />,
    );
    fireEvent.click(screen.getByTestId("edit-1"));
    expect(onRowActivate).not.toHaveBeenCalled();
  });

  it("does not activate the row when a click lands on an in-row control rendered through a portal", () => {
    const onRowActivate = vi.fn();
    const withPortalAction: DataTableColumn<Bank>[] = [
      ...columns,
      {
        id: "actions",
        header: "Actions",
        // Dialogs / dropdown menus / popovers render their content into
        // document.body via a React portal. The portal's DOM node is NOT a
        // descendant of the <tr>, but React synthetic events still bubble
        // through the React tree to the row's onClick — so a click on a
        // portaled in-row control (e.g. the Cancel / Confirm button of a
        // delete dialog) must NOT be mistaken for a row activation.
        cell: (r) =>
          createPortal(
            <button type="button" data-testid={`portal-edit-${r.id}`}>
              Edit
            </button>,
            document.body,
          ),
      },
    ];
    renderWithIntl(
      <DataTable
        columns={withPortalAction}
        data={banks}
        rowKey={(r) => r.id}
        caption="Banks"
        onRowActivate={onRowActivate}
      />,
    );
    fireEvent.click(screen.getByTestId("portal-edit-1"));
    expect(onRowActivate).not.toHaveBeenCalled();
  });

  it("does not activate the row when Enter is pressed on an in-row control", () => {
    const onRowActivate = vi.fn();
    const withAction: DataTableColumn<Bank>[] = [
      ...columns,
      {
        id: "actions",
        header: "Actions",
        cell: (r) => (
          <button type="button" data-testid={`edit-${r.id}`}>
            Edit
          </button>
        ),
      },
    ];
    renderWithIntl(
      <DataTable
        columns={withAction}
        data={banks}
        rowKey={(r) => r.id}
        caption="Banks"
        onRowActivate={onRowActivate}
      />,
    );
    fireEvent.keyDown(screen.getByTestId("edit-1"), { key: "Enter" });
    expect(onRowActivate).not.toHaveBeenCalled();
  });

  it("supports multi-selection via checkbox", () => {
    const onChange = vi.fn();
    renderWithIntl(
      <DataTable
        columns={columns}
        data={banks}
        rowKey={(r) => r.id}
        caption="Banks"
        selection={{ mode: "multi", selected: new Set(), onChange }}
      />,
    );
    fireEvent.click(screen.getByLabelText("Select row 1"));
    expect(onChange).toHaveBeenCalledWith(new Set(["1"]));
  });

  it("supports keyboard activation via Enter", () => {
    const onRowActivate = vi.fn();
    renderWithIntl(
      <DataTable
        columns={columns}
        data={banks}
        rowKey={(r) => r.id}
        caption="Banks"
        onRowActivate={onRowActivate}
      />,
    );
    const firstRow = screen.getByText("Acme Bank").closest("tr") as HTMLTableRowElement;
    firstRow.focus();
    fireEvent.keyDown(firstRow, { key: "Enter" });
    expect(onRowActivate).toHaveBeenCalledWith(banks[0]);
  });

  it("emits a fixed-layout colgroup with one col per column plus the selection col", () => {
    const budgetColumns: DataTableColumn<Bank>[] = [
      { id: "name", header: "Name", cell: (r) => r.name },
      { id: "iban", header: "IBAN", cell: (r) => r.iban, colClassName: "w-32" },
    ];
    const { container } = renderWithIntl(
      <DataTable
        columns={budgetColumns}
        data={banks}
        rowKey={(r) => r.id}
        caption="Banks"
        layout="fixed"
        selection={{ mode: "multi", selected: new Set(), onChange: vi.fn() }}
      />,
    );
    const table = screen.getByRole("table");
    expect(table.className).toContain("table-fixed");
    const colgroup = container.querySelector("colgroup");
    expect(colgroup).not.toBeNull();
    const cols = colgroup?.querySelectorAll("col") ?? [];
    expect(cols).toHaveLength(budgetColumns.length + 1);
    expect(cols[0]?.className).toContain("w-10");
    expect(cols[2]?.className).toContain("w-32");
  });

  it("renders no colgroup and no table-fixed when layout is not set", () => {
    const { container } = renderWithIntl(
      <DataTable columns={columns} data={banks} rowKey={(r) => r.id} caption="Banks" />,
    );
    expect(screen.getByRole("table").className).not.toContain("table-fixed");
    expect(container.querySelector("colgroup")).toBeNull();
  });
});
