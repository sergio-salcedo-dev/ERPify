import { englishResourceListCopy } from "./_resourceListCopy";
import { beforeAll, beforeEach, describe, expect, it, vi } from "vitest";
import { act, fireEvent, render, screen, waitFor } from "@testing-library/react";
import { container } from "@/context/shared/dependency-injection/infrastructure/Container";
import { useQueryState } from "@/context/shared/resource/application/createQueryState";
import { useResourceList } from "@/context/shared/resource/application/useResourceList";
import { SortDirection } from "@/context/shared/search/domain/SortDirection";
import type { ResourceSearchPage } from "@/context/shared/resource/domain/CrudRepository";
import type { ProblemDetails } from "@/context/shared/error/domain/ProblemDetails";
import { HttpError } from "@/context/shared/http-client/domain/HttpError";

vi.mock("@/context/shared/notification/infrastructure/Toast", () => ({
  toastNotifier: { success: vi.fn(), error: vi.fn(), info: vi.fn(), warning: vi.fn() },
}));

interface Row {
  id: string;
  name: string;
}
type RowFilter = Record<string, never>;

const REPO_KEY = "InteractionsResourceListRepository";
const NAV_KEY = "InteractionsResourceListNavigator";
const BULK_DELETE = "interactions-list__bulk-delete";

const search = vi.fn<() => Promise<ResourceSearchPage<Row>>>();
const follow = vi.fn<(link: string) => Promise<ResourceSearchPage<Row>>>();

function rows(...ids: string[]): Row[] {
  return ids.map((id) => ({ id, name: `name ${id}` }));
}

function page(items: Row[], prev: string | null, next: string | null): ResourceSearchPage<Row> {
  return {
    items,
    hasPrev: prev !== null,
    hasNext: next !== null,
    count: null,
    links: { prev, next },
  };
}

const FIRST = page(rows("a", "b", "c"), null, "L2");
const PAGES: Record<string, ResourceSearchPage<Row>> = {
  L1: FIRST,
  L2: page(rows("d", "e", "f"), "L1", "L3"),
  L3: page(rows("g"), "L2", null),
};

const BULK_PROBLEM: ProblemDetails = {
  type: "about:blank",
  title: "Not found",
  status: 404,
  detail: "gone",
  instance: "instance-bulk",
  "correlation-id": "correlation-bulk",
};

beforeAll(() => {
  container.bind(REPO_KEY).toConstantValue({
    search,
    find: vi.fn(),
    create: vi.fn(),
    update: vi.fn(),
    delete: vi.fn(),
  });
  container.bind(NAV_KEY).toConstantValue({ follow });
});

beforeEach(() => {
  search.mockReset();
  follow.mockReset();
  search.mockResolvedValue(FIRST);
  follow.mockImplementation(async (link) => PAGES[link]);
});

function Harness({ rowFocusTestIds }: Readonly<{ rowFocusTestIds?: (id: string) => string[] }>) {
  const query = useQueryState<RowFilter>({
    emptyFilter: {},
    defaultSort: null,
    defaultPageSize: 3,
  });
  const { listContainerRef, ...list } = useResourceList<Row, RowFilter, { name: string }>({
    repositoryKey: REPO_KEY,
    navigatorKey: NAV_KEY,
    query,
    toCriteria: (_filter, sort, limit) => ({ filters: [], sort, limit }),
    hasActiveFilter: () => false,
    getLabel: (row) => row.name,
    copy: englishResourceListCopy({ entitySingular: "row", entityPlural: "rows" }),
    rowFocusTestIds,
    bulkDeleteTestId: BULK_DELETE,
  });
  const sortByName = () => query.setSort({ field: "name", direction: SortDirection.ASC });
  return (
    <div>
      <button type="button" data-testid="outside" onClick={sortByName}>
        outside
      </button>
      <div ref={listContainerRef} tabIndex={-1} data-testid="list">
        <span data-testid="state">{list.state}</span>
        <span data-testid="ids">{list.items.map((r) => r.id).join(",")}</span>
        <span data-testid="selected">{[...list.selectedIds].join(",")}</span>
        <span data-testid="announcement">{list.selectionAnnouncement}</span>
        {list.items.map((row) => (
          <div key={row.id}>
            <button type="button" data-testid={`row-${row.id}`}>
              {row.name}
            </button>
            <button
              type="button"
              data-testid={`toggle-${row.id}`}
              onClick={() => list.toggleSelect(row.id)}
            >
              toggle
            </button>
            <button
              type="button"
              data-testid={`delete-${row.id}`}
              onClick={() => list.deleteItem(row.id)}
            >
              delete
            </button>
          </div>
        ))}
        <button type="button" data-testid="toolbar-sort" onClick={sortByName}>
          sort from the toolbar
        </button>
        <button type="button" data-testid="toolbar-prev" onClick={list.paginationActions.goPrev}>
          prev from the toolbar
        </button>
        {list.state === "ready" ? (
          <>
            <button type="button" data-testid="prev" onClick={list.paginationActions.goPrev}>
              prev
            </button>
            <button type="button" data-testid="next" onClick={list.paginationActions.goNext}>
              next
            </button>
            <button type="button" data-testid="page-size" onClick={() => query.setPageSize(50)}>
              page size
            </button>
            <button type="button" data-testid="header-sort" onClick={sortByName}>
              sort from the header
            </button>
          </>
        ) : null}
        <button
          type="button"
          data-testid="bulk-error"
          onClick={() => list.setDeleteError({ problem: BULK_PROBLEM, itemId: "a", scope: "bulk" })}
        >
          bulk error
        </button>
        <button
          type="button"
          data-testid="refresh"
          onClick={() => {
            void list.handleDeleteErrorRefresh();
          }}
        >
          refresh
        </button>
        {list.state === "error" ? (
          <button
            type="button"
            data-testid="retry"
            onClick={() => {
              void list.reload();
            }}
          >
            retry
          </button>
        ) : null}
        <button type="button" data-testid="silent-reload" onClick={() => list.silentReload()}>
          silent reload
        </button>
        {list.selectedIds.size > 0 ? (
          <button type="button" data-testid={BULK_DELETE}>
            bulk delete
          </button>
        ) : null}
      </div>
    </div>
  );
}

function text(testId: string): string | null {
  return screen.getByTestId(testId).textContent;
}

async function renderReady(props: Parameters<typeof Harness>[0] = {}): Promise<void> {
  render(<Harness {...props} />);
  await waitFor(() => expect(text("state")).toBe("ready"));
  expect(text("ids")).toBe("a,b,c");
}

describe("useResourceList — previous page", () => {
  it("follows the server-issued prev link back to the earlier page", async () => {
    await renderReady();
    fireEvent.click(screen.getByTestId("next"));
    await waitFor(() => expect(text("ids")).toBe("d,e,f"));

    fireEvent.click(screen.getByTestId("prev"));

    await waitFor(() => expect(text("ids")).toBe("a,b,c"));
    expect(follow).toHaveBeenLastCalledWith("L1");
  });

  it("does nothing on the first page, where the envelope carries no prev link", async () => {
    await renderReady();

    fireEvent.click(screen.getByTestId("prev"));

    expect(follow).not.toHaveBeenCalled();
    expect(text("ids")).toBe("a,b,c");
  });

  it("ignores a prev click while the next page is still loading", async () => {
    await renderReady();
    fireEvent.click(screen.getByTestId("next"));
    await waitFor(() => expect(text("ids")).toBe("d,e,f"));

    // Both clicks land before the L3 load settles; the prev one would otherwise
    // re-follow this page's prev link and overrule the navigation in flight.
    fireEvent.click(screen.getByTestId("next"));
    fireEvent.click(screen.getByTestId("toolbar-prev"));

    await waitFor(() => expect(text("ids")).toBe("g"));
    expect(follow.mock.calls.map(([link]) => link)).toEqual(["L2", "L3"]);
  });
});

describe("useResourceList — focus while the rows are replaced", () => {
  it.each(["next", "page-size", "header-sort"])(
    "moves the focus to the list when %s leaves the screen with the rows",
    async (control) => {
      await renderReady();
      screen.getByTestId(control).focus();
      fireEvent.click(screen.getByTestId(control));

      expect(screen.queryByTestId(control)).toBeNull();
      expect(screen.getByTestId("list")).toHaveFocus();
      await waitFor(() => expect(text("state")).toBe("ready"));
    },
  );

  it.each(["toolbar-sort", "outside"])(
    "leaves the focus on %s, which stays on screen",
    async (control) => {
      await renderReady();
      screen.getByTestId(control).focus();
      fireEvent.click(screen.getByTestId(control));

      await waitFor(() => expect(search).toHaveBeenCalledTimes(2));
      expect(screen.getByTestId(control)).toHaveFocus();
      await waitFor(() => expect(text("state")).toBe("ready"));
      expect(screen.getByTestId(control)).toHaveFocus();
    },
  );

  it("moves the focus to the list on a step back", async () => {
    await renderReady();
    fireEvent.click(screen.getByTestId("next"));

    await waitFor(() => expect(text("ids")).toBe("d,e,f"));
    screen.getByTestId("prev").focus();
    fireEvent.click(screen.getByTestId("prev"));

    expect(screen.getByTestId("list")).toHaveFocus();
  });

  it("moves the focus to the list on a retry", async () => {
    search.mockRejectedValueOnce(new Error("network down"));
    render(<Harness />);
    (await screen.findByTestId("retry")).focus();
    fireEvent.click(screen.getByTestId("retry"));

    expect(screen.getByTestId("list")).toHaveFocus();
    await waitFor(() => expect(text("state")).toBe("ready"));
  });

  it("leaves the focus alone when there is no page to step to", async () => {
    await renderReady();
    screen.getByTestId("prev").focus();
    fireEvent.click(screen.getByTestId("prev"));

    expect(screen.getByTestId("prev")).toHaveFocus();
  });
});

describe("useResourceList — navigation during a silent refresh", () => {
  it("follows a next click, and the refresh that lands late does not bring the first page back", async () => {
    await renderReady();
    let finishRefresh: (result: ResourceSearchPage<Row>) => void = () => undefined;
    search.mockImplementationOnce(() => new Promise((resolve) => (finishRefresh = resolve)));
    fireEvent.click(screen.getByTestId("silent-reload"));
    expect(text("state")).toBe("ready");

    fireEvent.click(screen.getByTestId("next"));
    await waitFor(() => expect(text("ids")).toBe("d,e,f"));

    await act(async () => finishRefresh(FIRST));
    expect(text("ids")).toBe("d,e,f");
  });

  it("follows a prev click", async () => {
    await renderReady();
    fireEvent.click(screen.getByTestId("next"));
    await waitFor(() => expect(text("ids")).toBe("d,e,f"));
    follow.mockImplementationOnce(() => new Promise(() => undefined));
    fireEvent.click(screen.getByTestId("silent-reload"));

    fireEvent.click(screen.getByTestId("prev"));

    await waitFor(() => expect(text("ids")).toBe("a,b,c"));
  });
});

describe("useResourceList — selection", () => {
  it("toggling a selected id deselects it", async () => {
    await renderReady();

    fireEvent.click(screen.getByTestId("toggle-b"));
    expect(text("selected")).toBe("b");

    fireEvent.click(screen.getByTestId("toggle-b"));
    expect(text("selected")).toBe("");
  });

  it("deleting a selected row also drops it from the selection", async () => {
    await renderReady();
    fireEvent.click(screen.getByTestId("toggle-a"));
    fireEvent.click(screen.getByTestId("toggle-b"));
    expect(text("selected")).toBe("a,b");

    fireEvent.click(screen.getByTestId("delete-b"));

    expect(text("ids")).toBe("a,c");
    expect(text("selected")).toBe("a");
  });

  it("Escape on the list clears a non-empty selection", async () => {
    await renderReady();
    fireEvent.click(screen.getByTestId("toggle-a"));
    expect(text("selected")).toBe("a");

    fireEvent.keyDown(screen.getByTestId("list"), { key: "Escape" });

    expect(text("selected")).toBe("");
  });

  it("announces the selected count, then that the selection was cleared", async () => {
    await renderReady();

    fireEvent.click(screen.getByTestId("toggle-a"));
    fireEvent.click(screen.getByTestId("toggle-c"));
    await waitFor(() => expect(text("announcement")).toBe("2 selected"));

    fireEvent.keyDown(screen.getByTestId("list"), { key: "Escape" });
    await waitFor(() => expect(text("announcement")).toBe("Selection cleared"));
  });
});

describe("useResourceList — focus after a single delete", () => {
  it("focuses the neighbour row when one of the configured testids matches it", async () => {
    await renderReady({ rowFocusTestIds: (id) => [`row-${id}`] });

    fireEvent.click(screen.getByTestId("delete-a"));

    expect(screen.getByTestId("row-b")).toHaveFocus();
  });

  it("falls back to the list container when no element carries the neighbour's testid", async () => {
    await renderReady({ rowFocusTestIds: (id) => [`missing-row-${id}`] });

    fireEvent.click(screen.getByTestId("delete-a"));

    expect(screen.getByTestId("list")).toHaveFocus();
  });
});

describe("useResourceList — focus after a bulk-error refresh", () => {
  it("focuses the bulk delete control when rows are still selected", async () => {
    await renderReady();
    fireEvent.click(screen.getByTestId("toggle-a"));
    fireEvent.click(screen.getByTestId("bulk-error"));

    fireEvent.click(screen.getByTestId("refresh"));

    await waitFor(() => expect(screen.getByTestId(BULK_DELETE)).toHaveFocus());
  });

  it("focuses the list container when nothing is left selected", async () => {
    await renderReady();
    fireEvent.click(screen.getByTestId("bulk-error"));
    screen.getByTestId("outside").focus();

    fireEvent.click(screen.getByTestId("refresh"));

    await waitFor(() => expect(screen.getByTestId("list")).toHaveFocus());
  });

  it("abandons the pending focus when the refresh fails, so a later retry leaves focus alone", async () => {
    await renderReady();
    fireEvent.click(screen.getByTestId("bulk-error"));
    const outside = screen.getByTestId("outside");
    outside.focus();

    search.mockRejectedValueOnce(new HttpError({ ...BULK_PROBLEM, status: 500 }));
    fireEvent.click(screen.getByTestId("refresh"));
    await waitFor(() => expect(text("state")).toBe("error"));
    expect(outside).toHaveFocus();

    fireEvent.click(screen.getByTestId("retry"));
    await waitFor(() => expect(text("state")).toBe("ready"));
    await act(async () => {});

    expect(outside).toHaveFocus();
  });
});
