import { beforeEach, describe, expect, it, vi } from "vitest";
import { fireEvent, screen, waitFor } from "@testing-library/react";
import { HttpError } from "@/context/shared/http-client/domain/HttpError";
import { SortDirection } from "@/context/shared/search/domain/SortDirection";
import { BANKS_PAGE_SIZE_DEFAULT } from "@/app/backoffice/banks/_lib/paginate";
import { ACME, BETA, searchPage } from "./_fixtures";
import { renderWithRows } from "./_render";

vi.mock("next/navigation", async () => (await import("./_mocks")).routerMock());

const { searchRun, follow } = vi.hoisted(() => ({ searchRun: vi.fn(), follow: vi.fn() }));
vi.mock("@/context/shared/dependency-injection/infrastructure/Container", async () =>
  (await import("./_mocks")).containerMock({
    BackOfficeBankCrudRepository: { search: searchRun },
    BackOfficeBankResourceNavigator: { follow },
  }),
);

vi.mock("@/context/shared/notification/infrastructure/Toast", async () =>
  (await import("./_mocks")).toastNotifierMock(),
);

// Neutralise the Mercure subscription: unmocked, useBankRealtime spins up
// fetch/EventSource churn that flakes under parallel CI load.
vi.mock("@/context/backoffice/bank/infrastructure/bankRealtime", async () =>
  (await import("./_mocks")).bankRealtimeMock(),
);

const NEXT_LINK = "/api/back_office/banks?after=opaque-cursor&limit=25";
const PREV_LINK = "/api/back_office/banks?before=opaque-cursor&limit=25";

/**
 * Shared entry point for both cases: land on page 1, follow the server-issued
 * `next` link, and prove the paginated request rode the link (cursor) through
 * the navigator — never the criteria-search path.
 */
async function paginateForward(): Promise<void> {
  searchRun.mockResolvedValue(
    searchPage([ACME], { hasNext: true, links: { next: NEXT_LINK, prev: null } }),
  );
  follow.mockResolvedValue(
    searchPage([BETA], { hasPrev: true, links: { next: null, prev: PREV_LINK } }),
  );

  await renderWithRows();
  expect(searchRun).toHaveBeenCalledTimes(1);

  fireEvent.click(screen.getByRole("button", { name: "Next page" }));
  await screen.findByTestId(`banks-table__row-${BETA.id}`);

  expect(follow).toHaveBeenCalledTimes(1);
  expect(follow).toHaveBeenCalledWith(NEXT_LINK);
  // The cursor travelled inside the link: no second criteria search fired.
  expect(searchRun).toHaveBeenCalledTimes(1);
}

describe("BanksListPage — a dead cursor restarts the list (W8)", () => {
  beforeEach(() => {
    vi.resetAllMocks();
  });

  const DEAD_CURSOR = new HttpError({
    type: "invalid-cursor",
    title: "The pagination cursor is invalid.",
    status: 422,
    instance: "i",
    "correlation-id": "c",
  });

  it("reads the first page of the same query, once, and shows no error", async () => {
    searchRun
      .mockResolvedValueOnce(
        searchPage([ACME], { hasNext: true, links: { next: NEXT_LINK, prev: null } }),
      )
      .mockResolvedValueOnce(searchPage([BETA]));
    follow.mockRejectedValueOnce(DEAD_CURSOR);

    await renderWithRows();
    fireEvent.click(screen.getByRole("button", { name: "Next page" }));

    await screen.findByTestId(`banks-table__row-${BETA.id}`);
    expect(follow).toHaveBeenCalledTimes(1);
    expect(searchRun).toHaveBeenCalledTimes(2);
    expect(searchRun.mock.calls[1]).toEqual(searchRun.mock.calls[0]);
    expect(screen.queryByText("The pagination cursor is invalid.")).not.toBeInTheDocument();
  });

  it("shows the problem when the restarted read is refused the same way", async () => {
    searchRun
      .mockResolvedValueOnce(
        searchPage([ACME], { hasNext: true, links: { next: NEXT_LINK, prev: null } }),
      )
      .mockRejectedValueOnce(DEAD_CURSOR);
    follow.mockRejectedValueOnce(DEAD_CURSOR);

    await renderWithRows();
    fireEvent.click(screen.getByRole("button", { name: "Next page" }));

    await screen.findByText("The pagination cursor is invalid.");
    expect(follow).toHaveBeenCalledTimes(1);
    expect(searchRun).toHaveBeenCalledTimes(2);
  });
});

describe("BanksListPage — query change discards the active cursor (W8)", () => {
  beforeEach(() => {
    vi.clearAllMocks();
  });

  it("a sort change drops the cursor: the next request is a criteria search, not a link replay", async () => {
    await paginateForward();

    fireEvent.click(screen.getByRole("button", { name: "Filters" }));
    fireEvent.change(screen.getByRole("combobox", { name: "Sort by" }), {
      target: { value: "createdAt" },
    });

    await waitFor(() => expect(searchRun).toHaveBeenCalledTimes(2));
    // The stale link is never replayed under the new sort.
    expect(follow).toHaveBeenCalledTimes(1);
    // Exact-match criteria: filters/sort/limit only — no after/before survives.
    expect(searchRun).toHaveBeenLastCalledWith({
      filters: [],
      sort: { field: "createdAt", direction: SortDirection.ASC },
      limit: BANKS_PAGE_SIZE_DEFAULT,
    });
  });

  it("a filter change drops the cursor: the debounced search goes out without after/before", async () => {
    await paginateForward();

    fireEvent.change(screen.getByRole("searchbox", { name: "Search banks by name" }), {
      target: { value: "acme" },
    });

    // The name filter debounces ~300ms before committing; waitFor polls it out.
    await waitFor(() => expect(searchRun).toHaveBeenCalledTimes(2));
    expect(follow).toHaveBeenCalledTimes(1);
    expect(searchRun).toHaveBeenLastCalledWith({
      filters: [{ field: "name", operator: "contains", value: "acme" }],
      sort: { field: "name", direction: SortDirection.ASC },
      limit: BANKS_PAGE_SIZE_DEFAULT,
    });
  });
});
