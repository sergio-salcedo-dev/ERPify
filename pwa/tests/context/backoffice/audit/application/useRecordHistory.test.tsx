import { beforeEach, describe, expect, it, vi } from "vitest";
import { act, renderHook, waitFor } from "@testing-library/react";
import { container } from "@/context/shared/dependency-injection/infrastructure/Container";
import { useRecordHistory } from "@/context/backoffice/audit/application/useRecordHistory";
import { recordHistoryCriteria } from "@/context/backoffice/audit/application/recordHistory";
import { ViewStatus } from "@/context/shared/view-state/domain/ViewState";
import { HttpError } from "@/context/shared/http-client/domain/HttpError";
import type { AuditTimelinePage } from "@/context/backoffice/audit/domain/AuditTimelineRepository";

vi.mock("@/context/shared/dependency-injection/infrastructure/Container", () => ({
  container: { get: vi.fn() },
}));

const BANK = { resourceType: "Bank", resourceId: "0190a001-0000-7000-8000-00000000b001" };
const OTHER_BANK = { resourceType: "Bank", resourceId: "0190a001-0000-7000-8000-00000000b002" };

function pageOf(ids: string[], next: string | null): AuditTimelinePage {
  return {
    entries: ids.map((id) => ({
      id,
      occurredOn: "2026-06-12T12:00:00.000000+00:00",
      level: "change",
      action: "BANK_UPDATED",
      actorType: "user",
      actorId: "0190a001-0000-7000-8000-0000000000a1",
      correlationId: "0190a001-0000-7000-8000-0000000000c1",
      resourceType: "Bank",
      resourceId: BANK.resourceId,
      actorErased: false,
      resourceErased: false,
    })),
    hasNext: next !== null,
    hasPrev: false,
    count: null,
    links: { next, prev: null },
  };
}

function bind(repository: unknown, navigator: unknown): void {
  vi.mocked(container.get).mockImplementation((key) =>
    key === "BackOfficeAuditTimelineRepository" ? repository : navigator,
  );
}

const DEAD_CURSOR = {
  type: "invalid-cursor",
  title: "The pagination cursor is invalid.",
  status: 422,
  instance: "i",
  "correlation-id": "c",
};

const PROBLEM = {
  type: "access-denied",
  title: "Forbidden",
  status: 403,
  instance: "i",
  "correlation-id": "c",
};

beforeEach(() => {
  vi.mocked(container.get).mockReset();
});

describe("useRecordHistory", () => {
  it("searches the record's change rows and reports READY", async () => {
    const repository = { search: vi.fn().mockResolvedValue(pageOf(["e1", "e2"], "/next")) };
    bind(repository, { follow: vi.fn() });

    const { result } = renderHook(() => useRecordHistory(BANK));

    await waitFor(() => expect(result.current.status).toBe(ViewStatus.READY));
    expect(repository.search).toHaveBeenCalledWith(recordHistoryCriteria(BANK));
    expect(result.current.entries.map((entry) => entry.id)).toEqual(["e1", "e2"]);
    expect(result.current.hasMore).toBe(true);
  });

  it("reports EMPTY for a record with no change rows", async () => {
    bind({ search: vi.fn().mockResolvedValue(pageOf([], null)) }, { follow: vi.fn() });

    const { result } = renderHook(() => useRecordHistory(BANK));

    await waitFor(() => expect(result.current.status).toBe(ViewStatus.EMPTY));
    expect(result.current.hasMore).toBe(false);
  });

  it("reports ERROR with the API's problem when the first page fails", async () => {
    bind({ search: vi.fn().mockRejectedValue(new HttpError(PROBLEM)) }, { follow: vi.fn() });

    const { result } = renderHook(() => useRecordHistory(BANK));

    await waitFor(() => expect(result.current.status).toBe(ViewStatus.ERROR));
    expect(result.current.problem).toEqual(PROBLEM);
    expect(result.current.entries).toEqual([]);
  });

  it("follows the next link verbatim and appends what it returns", async () => {
    const navigator = { follow: vi.fn().mockResolvedValue(pageOf(["e3"], null)) };
    bind(
      { search: vi.fn().mockResolvedValue(pageOf(["e1", "e2"], "/next?cursor=abc")) },
      navigator,
    );

    const { result } = renderHook(() => useRecordHistory(BANK));
    await waitFor(() => expect(result.current.status).toBe(ViewStatus.READY));

    act(() => {
      result.current.loadMore();
    });

    await waitFor(() => expect(result.current.entries).toHaveLength(3));
    expect(navigator.follow).toHaveBeenCalledWith("/next?cursor=abc");
    expect(result.current.entries.map((entry) => entry.id)).toEqual(["e1", "e2", "e3"]);
    expect(result.current.hasMore).toBe(false);
    expect(result.current.status).toBe(ViewStatus.READY);
  });

  it("reads the history again from its first page, once, when the continuation's cursor is dead", async () => {
    const repository = {
      search: vi
        .fn()
        .mockResolvedValueOnce(pageOf(["e1"], "/next"))
        .mockResolvedValueOnce(pageOf(["e1", "e2"], null)),
    };
    const navigator = { follow: vi.fn().mockRejectedValue(new HttpError(DEAD_CURSOR)) };
    bind(repository, navigator);

    const { result } = renderHook(() => useRecordHistory(BANK));
    await waitFor(() => expect(result.current.status).toBe(ViewStatus.READY));

    act(() => {
      result.current.loadMore();
    });

    await waitFor(() => expect(result.current.entries).toHaveLength(2));
    expect(result.current.status).toBe(ViewStatus.READY);
    expect(result.current.moreProblem).toBeNull();
    expect(result.current.problem).toBeNull();
    expect(navigator.follow).toHaveBeenCalledTimes(1);
    expect(repository.search).toHaveBeenCalledTimes(2);
  });

  it("shows the problem when the first page itself is answered invalid-cursor", async () => {
    const repository = { search: vi.fn().mockRejectedValue(new HttpError(DEAD_CURSOR)) };
    bind(repository, { follow: vi.fn() });

    const { result } = renderHook(() => useRecordHistory(BANK));

    await waitFor(() => expect(result.current.status).toBe(ViewStatus.ERROR));
    expect(result.current.problem).toEqual(DEAD_CURSOR);
    expect(repository.search).toHaveBeenCalledTimes(1);
  });

  it("keeps the entries on screen and stays resumable when a continuation fails", async () => {
    const navigator = {
      follow: vi
        .fn()
        .mockRejectedValueOnce(new HttpError(PROBLEM))
        .mockResolvedValueOnce(pageOf(["e2"], null)),
    };
    bind({ search: vi.fn().mockResolvedValue(pageOf(["e1"], "/next")) }, navigator);

    const { result } = renderHook(() => useRecordHistory(BANK));
    await waitFor(() => expect(result.current.status).toBe(ViewStatus.READY));

    act(() => {
      result.current.loadMore();
    });
    await waitFor(() => expect(result.current.moreProblem).toEqual(PROBLEM));
    expect(result.current.entries.map((entry) => entry.id)).toEqual(["e1"]);
    expect(result.current.status).toBe(ViewStatus.READY);
    expect(result.current.hasMore).toBe(true);

    act(() => {
      result.current.loadMore();
    });
    await waitFor(() => expect(result.current.entries).toHaveLength(2));
    expect(result.current.moreProblem).toBeNull();
  });

  it("does not issue a second continuation while one is in flight", async () => {
    let release: (page: AuditTimelinePage) => void = () => undefined;
    const navigator = {
      follow: vi.fn().mockReturnValue(
        new Promise<AuditTimelinePage>((resolve) => {
          release = resolve;
        }),
      ),
    };
    bind({ search: vi.fn().mockResolvedValue(pageOf(["e1"], "/next")) }, navigator);

    const { result } = renderHook(() => useRecordHistory(BANK));
    await waitFor(() => expect(result.current.status).toBe(ViewStatus.READY));

    let started: boolean[] = [];
    act(() => {
      started = [result.current.loadMore(), result.current.loadMore()];
    });
    // The caller hands focus on only for a load that started, so the answer has to tell them apart.
    expect(started).toEqual([true, false]);
    expect(navigator.follow).toHaveBeenCalledTimes(1);

    await act(async () => release(pageOf(["e2"], null)));
    expect(result.current.entries.map((entry) => entry.id)).toEqual(["e1", "e2"]);
  });

  it("drops an answer about a record that is no longer the one asked about", async () => {
    let releaseFirst: (page: AuditTimelinePage) => void = () => undefined;
    const search = vi
      .fn()
      .mockReturnValueOnce(
        new Promise<AuditTimelinePage>((resolve) => {
          releaseFirst = resolve;
        }),
      )
      .mockResolvedValueOnce(pageOf(["other"], null));
    bind({ search }, { follow: vi.fn() });

    const { result, rerender } = renderHook(({ record }) => useRecordHistory(record), {
      initialProps: { record: BANK },
    });
    rerender({ record: OTHER_BANK });
    await waitFor(() => expect(result.current.status).toBe(ViewStatus.READY));

    await act(async () => releaseFirst(pageOf(["stale"], null)));

    expect(result.current.entries.map((entry) => entry.id)).toEqual(["other"]);
  });

  it("reloads from the first page on demand", async () => {
    const search = vi
      .fn()
      .mockRejectedValueOnce(new Error("offline"))
      .mockResolvedValueOnce(pageOf(["e1"], null));
    bind({ search }, { follow: vi.fn() });

    const { result } = renderHook(() => useRecordHistory(BANK));
    await waitFor(() => expect(result.current.status).toBe(ViewStatus.ERROR));
    expect(result.current.problem?.title).toBe("Unexpected error");

    act(() => {
      result.current.reload();
    });

    await waitFor(() => expect(result.current.status).toBe(ViewStatus.READY));
    expect(result.current.problem).toBeNull();
  });

  it("sends one read when a reload is asked for twice in a row", async () => {
    let release: (page: AuditTimelinePage) => void = () => undefined;
    const search = vi
      .fn()
      .mockRejectedValueOnce(new Error("offline"))
      .mockReturnValueOnce(
        new Promise<AuditTimelinePage>((resolve) => {
          release = resolve;
        }),
      );
    bind({ search }, { follow: vi.fn() });
    const { result } = renderHook(() => useRecordHistory(BANK));
    await waitFor(() => expect(result.current.status).toBe(ViewStatus.ERROR));

    act(() => {
      result.current.reload();
      result.current.reload();
    });

    expect(search).toHaveBeenCalledTimes(2);
    await act(async () => release(pageOf(["e1"], null)));
    expect(result.current.status).toBe(ViewStatus.READY);
  });

  it("shows nothing of the previous record while another one loads", async () => {
    let release: (page: AuditTimelinePage) => void = () => undefined;
    const search = vi
      .fn()
      .mockResolvedValueOnce(pageOf(["e1"], "/next"))
      .mockReturnValueOnce(
        new Promise<AuditTimelinePage>((resolve) => {
          release = resolve;
        }),
      );
    bind({ search }, { follow: vi.fn() });
    const { result, rerender } = renderHook(({ record }) => useRecordHistory(record), {
      initialProps: { record: BANK },
    });
    await waitFor(() => expect(result.current.status).toBe(ViewStatus.READY));

    rerender({ record: OTHER_BANK });

    await waitFor(() => expect(result.current.status).toBe(ViewStatus.LOADING));
    expect(result.current.entries).toEqual([]);
    expect(result.current.hasMore).toBe(false);
    await act(async () => release(pageOf(["other"], null)));
    expect(result.current.entries.map((entry) => entry.id)).toEqual(["other"]);
  });

  it("drops an answer that arrives after the hook is gone", async () => {
    let release: (page: AuditTimelinePage) => void = () => undefined;
    const search = vi.fn().mockReturnValue(
      new Promise<AuditTimelinePage>((resolve) => {
        release = resolve;
      }),
    );
    bind({ search }, { follow: vi.fn() });
    const { result, unmount } = renderHook(() => useRecordHistory(BANK));

    unmount();
    await act(async () => release(pageOf(["late"], null)));

    expect(result.current.entries).toEqual([]);
    expect(result.current.status).toBe(ViewStatus.LOADING);
  });
});

describe("useRecordHistory — a record written after its history was read", () => {
  it("raises stale and reads nothing when the revision moves", async () => {
    const search = vi.fn().mockResolvedValue(pageOf(["e1"], null));
    bind({ search }, { follow: vi.fn() });
    const { result, rerender } = renderHook(({ revision }) => useRecordHistory(BANK, revision), {
      initialProps: { revision: "2026-06-12T12:00:00+00:00" },
    });
    await waitFor(() => expect(result.current.status).toBe(ViewStatus.READY));
    expect(result.current.stale).toBe(false);

    rerender({ revision: "2026-06-12T12:05:00+00:00" });

    expect(result.current.stale).toBe(true);
    expect(result.current.entries.map((entry) => entry.id)).toEqual(["e1"]);
    expect(search).toHaveBeenCalledTimes(1);
  });

  it("stays as it is when the revision is the same", async () => {
    const search = vi.fn().mockResolvedValue(pageOf(["e1"], null));
    bind({ search }, { follow: vi.fn() });
    const { result, rerender } = renderHook(({ revision }) => useRecordHistory(BANK, revision), {
      initialProps: { revision: "2026-06-12T12:00:00+00:00" },
    });
    await waitFor(() => expect(result.current.status).toBe(ViewStatus.READY));

    rerender({ revision: "2026-06-12T12:00:00+00:00" });

    expect(result.current.stale).toBe(false);
    expect(search).toHaveBeenCalledTimes(1);
  });

  it("reads once more on reload and is current again", async () => {
    const search = vi
      .fn()
      .mockResolvedValueOnce(pageOf(["e1"], null))
      .mockResolvedValueOnce(pageOf(["e2", "e1"], null));
    bind({ search }, { follow: vi.fn() });
    const { result, rerender } = renderHook(({ revision }) => useRecordHistory(BANK, revision), {
      initialProps: { revision: "r1" },
    });
    await waitFor(() => expect(result.current.status).toBe(ViewStatus.READY));
    rerender({ revision: "r2" });

    act(() => {
      result.current.reload();
    });

    await waitFor(() => expect(result.current.entries).toHaveLength(2));
    expect(search).toHaveBeenCalledTimes(2);
    expect(result.current.stale).toBe(false);
  });
});

describe("useRecordHistory — a page that cannot be continued", () => {
  it("reports truncated, never the end, when a page says more exists and names no link", async () => {
    const malformed = { ...pageOf(["e1"], null), hasNext: true };
    bind({ search: vi.fn().mockResolvedValue(malformed) }, { follow: vi.fn() });

    const { result } = renderHook(() => useRecordHistory(BANK));

    await waitFor(() => expect(result.current.status).toBe(ViewStatus.READY));
    expect(result.current.truncated).toBe(true);
    expect(result.current.hasMore).toBe(false);
  });

  it("stops offering a continuation whose link was refused before any request", async () => {
    const navigator = {
      follow: vi
        .fn()
        .mockRejectedValue(new Error("Refusing to follow a non-relative pagination link.")),
    };
    bind(
      { search: vi.fn().mockResolvedValue(pageOf(["e1"], "https://elsewhere.example/x")) },
      navigator,
    );
    const { result } = renderHook(() => useRecordHistory(BANK));
    await waitFor(() => expect(result.current.status).toBe(ViewStatus.READY));

    act(() => {
      result.current.loadMore();
    });

    await waitFor(() => expect(result.current.truncated).toBe(true));
    expect(result.current.hasMore).toBe(false);
    expect(result.current.moreProblem).toBeNull();
    expect(result.current.entries.map((entry) => entry.id)).toEqual(["e1"]);
  });
});
