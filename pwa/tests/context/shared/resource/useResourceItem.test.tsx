import { act, renderHook, waitFor } from "@testing-library/react";
import { beforeEach, describe, expect, it, vi } from "vitest";

const find = vi.hoisted(() => vi.fn());
vi.mock("@/context/shared/dependency-injection/infrastructure/Container", () => ({
  container: { get: () => ({ find }) },
}));

import { useResourceItem } from "@/context/shared/resource/application/useResourceItem";
import { ViewStatus } from "@/context/shared/view-state/domain/ViewState";

describe("useResourceItem", () => {
  beforeEach(() => {
    find.mockReset();
  });

  it("reports the failure of an item asked for again after another one took its place", async () => {
    find
      .mockResolvedValueOnce("A")
      .mockReturnValueOnce(new Promise(() => {}))
      .mockRejectedValueOnce(new Error("down"));
    const { result, rerender } = renderHook(({ id }) => useResourceItem<string, never>("R", id), {
      initialProps: { id: "a" },
    });
    await waitFor(() => expect(result.current.state).toBe(ViewStatus.READY));

    rerender({ id: "b" });
    rerender({ id: "a" });

    await waitFor(() => expect(result.current.state).toBe(ViewStatus.ERROR));
    expect(result.current.isStale).toBe(false);
  });

  it("says that it is reading until the answer arrives, whichever it is", async () => {
    find.mockResolvedValueOnce("A").mockRejectedValueOnce(new Error("down"));
    const { result } = renderHook(() => useResourceItem<string, never>("R", "a"));
    expect(result.current.isReading).toBe(true);
    await waitFor(() => expect(result.current.isReading).toBe(false));

    let reading: Promise<void> = Promise.resolve();
    act(() => {
      reading = result.current.reload();
    });
    expect(result.current.isReading).toBe(true);
    await act(() => reading);

    expect(result.current.isReading).toBe(false);
    expect(result.current.isStale).toBe(true);
  });
});
