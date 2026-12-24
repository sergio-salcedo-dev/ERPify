import { beforeEach, describe, expect, it, vi } from "vitest";
import { act, renderHook, waitFor } from "@testing-library/react";
import { container } from "@/context/shared/dependency-injection/infrastructure/Container";
import { useAuditEventDetail } from "@/context/backoffice/audit/application/useAuditEventDetail";
import { HttpError } from "@/context/shared/http-client/domain/HttpError";
import type { AuditEventDetail } from "@/context/backoffice/audit/domain/AuditChange";

vi.mock("@/context/shared/dependency-injection/infrastructure/Container", () => ({
  container: { get: vi.fn() },
}));

vi.mock("@/context/shared/observability/infrastructure", () => ({
  telemetry: { error: vi.fn(), warn: vi.fn(), info: vi.fn(), debug: vi.fn() },
}));

function detailOf(id: string): AuditEventDetail {
  return {
    id,
    occurredOn: "2026-06-12T12:00:00.000000+00:00",
    level: "change",
    action: "BANK_UPDATED",
    actorType: "system",
    actorId: null,
    correlationId: "c",
    resourceType: "Bank",
    resourceId: "r",
    actorErased: false,
    resourceErased: false,
    metadata: {},
  };
}

const NOT_FOUND = {
  type: "audit-event-not-found",
  title: "Not found",
  status: 404,
  instance: "i",
  "correlation-id": "c",
};

const findById = vi.fn();

beforeEach(() => {
  vi.clearAllMocks();
  vi.mocked(container.get).mockReturnValue({ findById });
});

describe("useAuditEventDetail", () => {
  it("reads nothing and reports nothing for no id", () => {
    const { result } = renderHook(() => useAuditEventDetail(null));

    expect(result.current).toMatchObject({ detail: null, loading: false, problem: null });
    expect(findById).not.toHaveBeenCalled();
  });

  it("reads the event and hands back its detail", async () => {
    findById.mockResolvedValue(detailOf("e1"));

    const { result } = renderHook(() => useAuditEventDetail("e1"));

    await waitFor(() => expect(result.current.detail?.id).toBe("e1"));
    expect(result.current.problem).toBeNull();
    expect(result.current.loading).toBe(false);
  });

  it("reports the API's problem when the read fails", async () => {
    findById.mockRejectedValue(new HttpError(NOT_FOUND));

    const { result } = renderHook(() => useAuditEventDetail("e1"));

    await waitFor(() => expect(result.current.problem).toEqual(NOT_FOUND));
    expect(result.current.detail).toBeNull();
    expect(result.current.loading).toBe(false);
  });

  it("clears a failure when another event is asked for", async () => {
    findById.mockRejectedValueOnce(new Error("offline")).mockResolvedValueOnce(detailOf("e2"));
    const { result, rerender } = renderHook(({ id }) => useAuditEventDetail(id), {
      initialProps: { id: "e1" as string | null },
    });
    await waitFor(() => expect(result.current.problem).not.toBeNull());

    rerender({ id: "e2" });

    await waitFor(() => expect(result.current.detail?.id).toBe("e2"));
    expect(result.current.problem).toBeNull();
  });

  it("clears a failure when the id is withdrawn", async () => {
    findById.mockRejectedValueOnce(new Error("offline"));
    const { result, rerender } = renderHook(({ id }) => useAuditEventDetail(id), {
      initialProps: { id: "e1" as string | null },
    });
    await waitFor(() => expect(result.current.problem).not.toBeNull());

    rerender({ id: null });

    await waitFor(() => expect(result.current.problem).toBeNull());
    expect(result.current.detail).toBeNull();
  });

  it("ignores a failure of an earlier read that lands after a newer one", async () => {
    let failFirst: (error: Error) => void = () => undefined;
    findById
      .mockReturnValueOnce(
        new Promise<AuditEventDetail>((_resolve, reject) => {
          failFirst = reject;
        }),
      )
      .mockResolvedValueOnce(detailOf("e2"));
    const { result, rerender } = renderHook(({ id }) => useAuditEventDetail(id), {
      initialProps: { id: "e1" as string | null },
    });
    rerender({ id: "e2" });
    await waitFor(() => expect(result.current.detail?.id).toBe("e2"));

    await act(async () => failFirst(new Error("late")));

    expect(result.current.problem).toBeNull();
    expect(result.current.detail?.id).toBe("e2");
  });

  it("reads the same event again on retry", async () => {
    findById.mockRejectedValueOnce(new Error("offline")).mockResolvedValueOnce(detailOf("e1"));
    const { result } = renderHook(() => useAuditEventDetail("e1"));
    await waitFor(() => expect(result.current.problem).not.toBeNull());

    act(() => {
      result.current.retry();
    });

    await waitFor(() => expect(result.current.detail?.id).toBe("e1"));
    expect(findById).toHaveBeenCalledTimes(2);
    expect(result.current.problem).toBeNull();
  });
});
