import { act, renderHook, waitFor } from "@testing-library/react";
import {
  afterEach,
  beforeEach,
  describe,
  expect,
  it,
  vi,
  type Mock,
  type MockInstance,
} from "vitest";
import {
  REARM_DELAY_MS,
  REOPEN_PAUSE_MS,
  useMercureRealtime,
} from "@/context/shared/real-time/infrastructure/useMercureRealtime";
import { container } from "@/context/shared/dependency-injection/infrastructure/Container";
import { HttpError } from "@/context/shared/http-client/domain/HttpError";
import {
  claimDeparture,
  DepartureReason,
  releaseDeparture,
} from "@/context/shared/navigation/application/departure";
import { forgetHeldMove, holdMove } from "@/context/shared/navigation/application/heldMove";
import { useOrganizationSwitch } from "@/context/shared/access/application/useOrganizationSwitch";
import type { ReactNode } from "react";
import { BANK_READER, WithSession } from "../../../../app/backoffice/banks/_session";
import { HttpStatus } from "@/context/shared/http-client/domain/HttpStatus";
import { telemetry } from "@/context/shared/observability/infrastructure";
import { mercureSubscriber } from "@/context/shared/real-time/infrastructure/BrowserMercureSubscriber";

vi.mock("@/context/shared/dependency-injection/infrastructure/Container", () => ({
  container: { get: vi.fn() },
}));

const { hardNavigate } = vi.hoisted(() => ({ hardNavigate: vi.fn() }));
vi.mock("@/context/shared/navigation/infrastructure/hardNavigate", () => ({ hardNavigate }));

const authorizeCall = vi.fn();

const ELSEWHERE = {
  id: "0190a001-0000-7000-8000-0000000000a2",
  organizationName: "Sur",
  active: false,
};

function SignedIn({ children }: Readonly<{ children: ReactNode }>): ReactNode {
  return WithSession({ session: BANK_READER, children });
}

const ANSWER = { data: { collection: "urn:test:topic" } };

/** The two refusals no retry can recover from, each named for its real-world cause. */
const TERMINAL_CASES: ReadonlyArray<[string, number]> = [
  ["a revoked permission", HttpStatus.FORBIDDEN],
  ["an expired session", HttpStatus.UNAUTHORIZED],
];

function refusal(status: number): HttpError {
  return new HttpError({
    type: status === HttpStatus.FORBIDDEN ? "forbidden" : "unauthenticated",
    title: "Refused",
    status,
    instance: "0190a001-0000-7000-8000-000000000001",
    "correlation-id": "0190a001-0000-7000-8000-000000000002",
  });
}

function renderFeed(): void {
  renderHook(() =>
    useMercureRealtime<unknown>({
      topics: [{ name: "collection" }],
      authorizePath: "/api/v1/test/realtime/authorize",
      parse: () => null,
      onEvent: () => {},
      scope: "realtime:test",
    }),
  );
}

/** Renders a feed whose stream is already open and hands back its error callback. */
async function renderOpenFeed(): Promise<{ onError: () => void; close: ReturnType<typeof vi.fn> }> {
  const close = vi.fn();
  let onError: (() => void) | undefined;
  vi.spyOn(mercureSubscriber, "subscribe").mockImplementation((_topics, _onMessage, opts) => {
    onError = opts?.onError;
    return { close };
  });

  renderFeed();

  await waitFor(() => expect(onError).toBeDefined());

  return { onError: onError as () => void, close };
}

beforeEach(() => {
  authorizeCall.mockResolvedValue(ANSWER);
  vi.mocked(container.get).mockImplementation(() => ({ get: authorizeCall }));
});

afterEach(() => {
  vi.restoreAllMocks();
  authorizeCall.mockReset();
});

describe("useMercureRealtime", () => {
  it("closes its stream while the organization changes, and catches up if the page stays", async () => {
    const { close } = await renderOpenFeed();

    act(() => void claimDeparture(DepartureReason.ORGANIZATION_SWITCH));
    expect(close).toHaveBeenCalledTimes(1);
    expect(mercureSubscriber.subscribe).toHaveBeenCalledTimes(1);

    act(() => releaseDeparture());
    await waitFor(() => expect(mercureSubscriber.subscribe).toHaveBeenCalledTimes(2));
    expect(vi.mocked(mercureSubscriber.subscribe).mock.lastCall?.[2]?.afterGap).toBe(true);
  });

  it("is closed by the switch itself once its request has left and before it is answered", async () => {
    const { close } = await renderOpenFeed();
    let agree!: () => void;
    const post = vi.fn(() => new Promise<void>((resolve) => (agree = resolve)));
    vi.mocked(container.get).mockImplementation(() => ({ switchOrganization: post }));
    const { result } = renderHook(() => useOrganizationSwitch("/backoffice"), {
      wrapper: SignedIn,
    });

    let switched!: Promise<void>;
    act(() => {
      switched = result.current.switchTo(ELSEWHERE);
      expect(post).toHaveBeenCalledTimes(1);
      expect(close).not.toHaveBeenCalled();
    });
    expect(close).toHaveBeenCalledTimes(1);

    await act(async () => {
      agree();
      await switched;
    });
    expect(hardNavigate).toHaveBeenCalledTimes(1);
    expect(mercureSubscriber.subscribe).toHaveBeenCalledTimes(1);
    act(() => releaseDeparture());
  });

  it("stays closed on a page that waits to be loaded for another session", async () => {
    const { close } = await renderOpenFeed();

    act(() => holdMove());

    expect(close).toHaveBeenCalledTimes(1);
    expect(mercureSubscriber.subscribe).toHaveBeenCalledTimes(1);
    act(() => forgetHeldMove());
  });

  it("keeps its stream through any other departure", async () => {
    const { close } = await renderOpenFeed();

    act(() => void claimDeparture(DepartureReason.SIGN_OUT));
    expect(close).not.toHaveBeenCalled();
    act(() => releaseDeparture());
  });

  it("routes an authorize failure through telemetry.warn", async () => {
    authorizeCall.mockRejectedValue(refusal(HttpStatus.UNAUTHORIZED));
    const warn = vi.spyOn(telemetry, "warn").mockImplementation(() => {});

    renderFeed();

    await waitFor(() =>
      expect(warn).toHaveBeenCalledWith("subscription skipped", {
        scope: "realtime:test",
        cause: expect.any(HttpError),
      }),
    );
  });

  it("does not open a stream when authorization is refused on mount", async () => {
    authorizeCall.mockRejectedValue(refusal(HttpStatus.FORBIDDEN));
    const subscribe = vi.spyOn(mercureSubscriber, "subscribe");
    vi.spyOn(telemetry, "warn").mockImplementation(() => {});

    renderFeed();

    await waitFor(() => expect(authorizeCall).toHaveBeenCalledTimes(1));
    expect(subscribe).not.toHaveBeenCalled();
  });

  it("does nothing when there are no topics", () => {
    renderHook(() =>
      useMercureRealtime<unknown>({
        topics: [],
        authorizePath: "/x",
        parse: () => null,
        onEvent: () => {},
        scope: "realtime:test",
      }),
    );

    expect(authorizeCall).not.toHaveBeenCalled();
  });

  it("authorizes then subscribes when topics are present", async () => {
    const subscribe = vi.spyOn(mercureSubscriber, "subscribe").mockReturnValue({ close: () => {} });

    renderFeed();

    await waitFor(() => expect(subscribe).toHaveBeenCalledTimes(1));
    expect(authorizeCall).toHaveBeenCalledTimes(1);
    expect(authorizeCall).toHaveBeenCalledWith("/api/v1/test/realtime/authorize");
    // Pin the binding key: the stub answers any identifier, so a renamed binding would
    // otherwise pass here and throw only at runtime.
    expect(container.get).toHaveBeenCalledWith("HttpClient");
    expect(subscribe).toHaveBeenCalledWith(
      ["urn:test:topic"],
      expect.any(Function),
      expect.objectContaining({ onError: expect.any(Function) }),
    );
  });

  it("routes a reconnect re-authorize failure through telemetry.warn", async () => {
    const warn = vi.spyOn(telemetry, "warn").mockImplementation(() => {});
    const { onError } = await renderOpenFeed();

    authorizeCall.mockRejectedValue(refusal(HttpStatus.INTERNAL_SERVER_ERROR));
    onError();

    await waitFor(() =>
      expect(warn).toHaveBeenCalledWith("subscriber-cookie refresh failed", {
        scope: "realtime:test",
        cause: expect.any(HttpError),
      }),
    );
  });

  it("keeps the stream alive when a reconnect re-authorize fails transiently", async () => {
    vi.spyOn(telemetry, "warn").mockImplementation(() => {});
    const { onError, close } = await renderOpenFeed();

    authorizeCall.mockRejectedValue(refusal(HttpStatus.INTERNAL_SERVER_ERROR));
    onError();

    await waitFor(() => expect(authorizeCall).toHaveBeenCalledTimes(2));
    expect(close).not.toHaveBeenCalled();
  });

  it.each(TERMINAL_CASES)(
    "abandons the stream after %s refuses the re-authorize",
    async (_case, status) => {
      const warn = vi.spyOn(telemetry, "warn").mockImplementation(() => {});
      const { onError, close } = await renderOpenFeed();

      authorizeCall.mockRejectedValue(refusal(status));
      onError();

      await waitFor(() => expect(close).toHaveBeenCalledTimes(1));
      expect(warn).toHaveBeenCalledWith("realtime authorization revoked", {
        scope: "realtime:test",
        cause: expect.any(HttpError),
      });

      // The transport keeps signalling while it retries; a closed stream must stay closed and
      // must never mint another doomed authorize. A leaked guard would call through here
      // synchronously, so assert straight after rather than waiting for a count already reached.
      onError();
      onError();

      expect(authorizeCall).toHaveBeenCalledTimes(2);
      expect(close).toHaveBeenCalledTimes(1);
    },
  );

  it("releases the in-flight guard even when reporting the failure throws", async () => {
    // The telemetry singleton fans out to real sinks; one of them throwing must not latch the
    // guard, or the feed would stop re-authorizing without ever having been abandoned.
    vi.spyOn(telemetry, "warn").mockImplementationOnce(() => {
      throw new Error("sink down");
    });
    const { onError, close } = await renderOpenFeed();

    authorizeCall.mockRejectedValue(refusal(HttpStatus.INTERNAL_SERVER_ERROR));
    onError();
    await waitFor(() => expect(authorizeCall).toHaveBeenCalledTimes(2));

    vi.spyOn(telemetry, "warn").mockImplementation(() => {});
    onError();

    await waitFor(() => expect(authorizeCall).toHaveBeenCalledTimes(3));
    expect(close).not.toHaveBeenCalled();
  });

  it("collapses concurrent stream errors into a single authorize attempt", async () => {
    vi.spyOn(telemetry, "warn").mockImplementation(() => {});
    const { onError, close } = await renderOpenFeed();

    let refuse: (error: HttpError) => void = () => {};
    authorizeCall.mockImplementation(
      () =>
        new Promise((_resolve, reject) => {
          refuse = reject;
        }),
    );

    onError();
    onError();
    onError();

    expect(authorizeCall).toHaveBeenCalledTimes(2);

    refuse(refusal(HttpStatus.FORBIDDEN));

    await waitFor(() => expect(close).toHaveBeenCalledTimes(1));
  });

  it("leaves the stream alone when the feed unmounts while a re-authorize is in flight", async () => {
    vi.spyOn(telemetry, "warn").mockImplementation(() => {});
    const close = vi.fn();
    let onError: (() => void) | undefined;
    vi.spyOn(mercureSubscriber, "subscribe").mockImplementation((_topics, _onMessage, opts) => {
      onError = opts?.onError;
      return { close };
    });

    const { unmount } = renderHook(() =>
      useMercureRealtime<unknown>({
        topics: [{ name: "collection" }],
        authorizePath: "/api/v1/test/realtime/authorize",
        parse: () => null,
        onEvent: () => {},
        scope: "realtime:test",
      }),
    );

    await waitFor(() => expect(onError).toBeDefined());

    let refuse: (error: HttpError) => void = () => {};
    authorizeCall.mockImplementation(
      () =>
        new Promise((_resolve, reject) => {
          refuse = reject;
        }),
    );
    onError?.();

    unmount();
    expect(close).toHaveBeenCalledTimes(1);

    refuse(refusal(HttpStatus.FORBIDDEN));

    await waitFor(() => expect(authorizeCall).toHaveBeenCalledTimes(2));
    expect(close).toHaveBeenCalledTimes(1);

    // A stream error queued before cleanup can still land afterwards; authorizing then would
    // cost a doomed request and let a 401 navigate a page the user has already left.
    onError?.();
    expect(authorizeCall).toHaveBeenCalledTimes(2);
  });

  it("reports an unrecognized payload through telemetry.warn without dispatching", async () => {
    let onMessage: ((data: unknown) => void) | undefined;
    vi.spyOn(mercureSubscriber, "subscribe").mockImplementation((_topics, message) => {
      onMessage = message;
      return { close: () => {} };
    });
    const warn = vi.spyOn(telemetry, "warn").mockImplementation(() => {});
    const onEvent = vi.fn();

    renderHook(() =>
      useMercureRealtime<unknown>({
        topics: [{ name: "collection" }],
        authorizePath: "/api/v1/test/realtime/authorize",
        parse: () => null, // never recognises the payload
        onEvent,
        scope: "realtime:test",
      }),
    );

    await waitFor(() => expect(onMessage).toBeDefined());
    onMessage?.({ type: "unknown" });

    expect(warn).toHaveBeenCalledWith("unrecognized realtime payload", { scope: "realtime:test" });
    expect(onEvent).not.toHaveBeenCalled();
  });

  it("invokes onReconnect when the subscriber reports a stream re-open", async () => {
    let onReconnect: (() => void) | undefined;
    vi.spyOn(mercureSubscriber, "subscribe").mockImplementation((_topics, _message, opts) => {
      onReconnect = opts?.onReconnect;
      return { close: () => {} };
    });
    const reconnect = vi.fn();

    renderHook(() =>
      useMercureRealtime<unknown>({
        topics: [{ name: "collection" }],
        authorizePath: "/api/v1/test/realtime/authorize",
        parse: () => null,
        onEvent: () => {},
        onReconnect: reconnect,
        scope: "realtime:test",
      }),
    );

    await waitFor(() => expect(onReconnect).toBeDefined());
    onReconnect?.();

    expect(reconnect).toHaveBeenCalledTimes(1);
  });

  it("opens the stream again on the topics the API answers now, and reconciles", async () => {
    const close = vi.fn();
    const opened: (readonly string[])[] = [];
    let onError: (() => void) | undefined;
    const afterGap: unknown[] = [];
    vi.spyOn(mercureSubscriber, "subscribe").mockImplementation((topics, _message, opts) => {
      opened.push(topics);
      afterGap.push(opts?.afterGap);
      onError = opts?.onError;
      return { close };
    });
    const reconnect = vi.fn();
    renderHook(() =>
      useMercureRealtime<unknown>({
        topics: [{ name: "collection" }],
        authorizePath: "/api/v1/test/realtime/authorize",
        parse: () => null,
        onEvent: () => {},
        onReconnect: reconnect,
        scope: "realtime:test",
      }),
    );
    await waitFor(() => expect(opened).toHaveLength(1));

    // The same topics leave the stream alone.
    onError?.();
    await waitFor(() => expect(authorizeCall).toHaveBeenCalledTimes(2));
    await Promise.resolve();
    expect(close).not.toHaveBeenCalled();

    authorizeCall.mockResolvedValue({ data: { collection: "urn:other:topic" } });
    await waitFor(() => {
      onError?.();
      expect(opened).toEqual([["urn:test:topic"], ["urn:other:topic"]]);
    });
    expect(close).toHaveBeenCalledTimes(1);
    // The refetch waits for the new stream: before it opens, it could miss what comes in between.
    expect(afterGap).toEqual([false, true]);
    expect(reconnect).not.toHaveBeenCalled();
  });

  it("keeps the stream when a re-authorize answers no topics, and says so", async () => {
    const warn = vi.spyOn(telemetry, "warn").mockImplementation(() => {});
    const { onError, close } = await renderOpenFeed();

    authorizeCall.mockResolvedValue(undefined);
    onError();

    await waitFor(() =>
      expect(warn).toHaveBeenCalledWith("realtime answered no topics", { scope: "realtime:test" }),
    );
    expect(close).not.toHaveBeenCalled();
  });

  describe("a stream the hub refuses", () => {
    beforeEach(() => {
      vi.useFakeTimers({ toFake: ["setTimeout", "clearTimeout", "Date"] });
    });

    afterEach(() => {
      vi.useRealTimers();
    });

    type StreamOptions = NonNullable<Parameters<typeof mercureSubscriber.subscribe>[2]>;

    async function renderCountingStreams(): Promise<{
      close: Mock<() => void>;
      streams: StreamOptions[];
    }> {
      const close = vi.fn();
      const streams: StreamOptions[] = [];
      vi.spyOn(mercureSubscriber, "subscribe").mockImplementation((_topics, _message, opts) => {
        streams.push(opts ?? {});
        return { close };
      });
      vi.spyOn(telemetry, "warn").mockImplementation(() => {});
      renderFeed();
      await vi.advanceTimersByTimeAsync(0);
      expect(streams).toHaveLength(1);

      return { close, streams };
    }

    it("is authorized and opened again at once, and paced while the hub goes on refusing", async () => {
      const { close, streams } = await renderCountingStreams();

      await vi.advanceTimersByTimeAsync(REOPEN_PAUSE_MS);
      streams[0]?.onRefused?.();
      await vi.advanceTimersByTimeAsync(0);
      expect(close).toHaveBeenCalledTimes(1);
      expect(authorizeCall).toHaveBeenCalledTimes(2);
      expect(streams).toHaveLength(2);
      expect(streams[1]?.afterGap).toBe(true);

      streams[1]?.onRefused?.();
      await vi.advanceTimersByTimeAsync(REOPEN_PAUSE_MS - 1);
      expect(streams).toHaveLength(2);
      await vi.advanceTimersByTimeAsync(1);
      expect(streams).toHaveLength(3);
    });

    it("keeps its pause, and is opened once, when it is refused while its cookie is being renewed", async () => {
      const { streams } = await renderCountingStreams();
      authorizeCall.mockResolvedValue({ data: { collection: "urn:other:topic" } });

      streams[0]?.onError?.();
      streams[0]?.onRefused?.();
      await vi.advanceTimersByTimeAsync(0);
      expect(streams).toHaveLength(1);
      await vi.advanceTimersByTimeAsync(REOPEN_PAUSE_MS);

      expect(streams).toHaveLength(2);
    });

    it("is not opened again once the session is over", async () => {
      const { streams } = await renderCountingStreams();
      authorizeCall.mockRejectedValue(refusal(HttpStatus.UNAUTHORIZED));

      streams[0]?.onRefused?.();
      await vi.advanceTimersByTimeAsync(REARM_DELAY_MS * 10);

      expect(streams).toHaveLength(1);
      expect(authorizeCall).toHaveBeenCalledTimes(3);
    });
  });

  describe("an API that answers no topics", () => {
    beforeEach(() => {
      vi.useFakeTimers({ toFake: ["setTimeout", "clearTimeout"] });
    });

    afterEach(() => {
      vi.useRealTimers();
    });

    it("opens no stream, says so, and asks again until there are some, then reconciles", async () => {
      const warn = vi.spyOn(telemetry, "warn").mockImplementation(() => {});
      let opened: (() => void) | undefined;
      const subscribe = vi
        .spyOn(mercureSubscriber, "subscribe")
        .mockImplementation((_topics, _message, opts) => {
          opened = opts?.afterGap ? opts.onReconnect : undefined;
          return { close: () => {} };
        });
      const reconnect = vi.fn();
      authorizeCall.mockResolvedValue(undefined);

      renderHook(() =>
        useMercureRealtime<unknown>({
          topics: [{ name: "collection" }],
          authorizePath: "/api/v1/test/realtime/authorize",
          parse: () => null,
          onEvent: () => {},
          onReconnect: reconnect,
          scope: "realtime:test",
        }),
      );
      await vi.waitFor(() =>
        expect(warn).toHaveBeenCalledWith("realtime answered no topics", {
          scope: "realtime:test",
        }),
      );

      await vi.advanceTimersByTimeAsync(REARM_DELAY_MS);
      await vi.waitFor(() => expect(authorizeCall).toHaveBeenCalledTimes(2));
      expect(subscribe).not.toHaveBeenCalled();

      authorizeCall.mockRejectedValue(refusal(HttpStatus.INTERNAL_SERVER_ERROR));
      await vi.advanceTimersByTimeAsync(REARM_DELAY_MS);
      await vi.waitFor(() => expect(authorizeCall).toHaveBeenCalledTimes(3));

      authorizeCall.mockResolvedValue(ANSWER);
      await vi.advanceTimersByTimeAsync(REARM_DELAY_MS);
      await vi.waitFor(() => expect(subscribe).toHaveBeenCalledTimes(1));
      expect(reconnect).not.toHaveBeenCalled();
      opened?.();
      expect(reconnect).toHaveBeenCalledTimes(1);
    });
  });

  describe("re-arm after a terminal denial", () => {
    function setVisibility(state: "visible" | "hidden"): void {
      Object.defineProperty(document, "visibilityState", { configurable: true, value: state });
    }

    async function denyOnce(): Promise<{
      subscribe: MockInstance<typeof mercureSubscriber.subscribe>;
      close: Mock<() => void>;
      onError: () => void;
      unmount: () => void;
    }> {
      vi.spyOn(telemetry, "warn").mockImplementation(() => {});
      const close = vi.fn();
      let onError: (() => void) | undefined;
      const subscribe = vi
        .spyOn(mercureSubscriber, "subscribe")
        .mockImplementation((_topics, _onMessage, opts) => {
          onError = opts?.onError;
          return { close };
        });
      const { unmount } = renderHook(() =>
        useMercureRealtime<unknown>({
          topics: [{ name: "collection" }],
          authorizePath: "/api/v1/test/realtime/authorize",
          parse: () => null,
          onEvent: () => {},
          scope: "realtime:test",
        }),
      );
      await vi.waitFor(() => expect(onError).toBeDefined());
      authorizeCall.mockRejectedValueOnce(refusal(HttpStatus.FORBIDDEN));
      (onError as () => void)();
      await vi.waitFor(() => expect(close).toHaveBeenCalledTimes(1));
      // Fake timers are installed by the caller before this point.
      authorizeCall.mockResolvedValue(ANSWER);

      return { subscribe, close, onError: onError as () => void, unmount };
    }

    beforeEach(() => {
      vi.useFakeTimers({ toFake: ["setTimeout", "clearTimeout"] });
    });

    afterEach(() => {
      vi.useRealTimers();
      setVisibility("visible");
    });

    it("re-opens the stream once, after the long interval, when authorize succeeds again", async () => {
      const { subscribe } = await denyOnce();
      expect(subscribe).toHaveBeenCalledTimes(1);

      // `vi.waitFor` ticks the fake clock while polling, so assert on halves, not on the edge.
      await vi.advanceTimersByTimeAsync(REARM_DELAY_MS / 2);
      expect(subscribe).toHaveBeenCalledTimes(1);

      await vi.advanceTimersByTimeAsync(REARM_DELAY_MS / 2);
      await vi.waitFor(() => expect(subscribe).toHaveBeenCalledTimes(2));
    });

    it("never loops: a second denial after the re-arm is final", async () => {
      const { subscribe, close } = await denyOnce();
      let secondOnError: (() => void) | undefined;
      subscribe.mockImplementation((_t, _m, opts) => {
        secondOnError = opts?.onError;
        return { close };
      });

      await vi.advanceTimersByTimeAsync(REARM_DELAY_MS);
      await vi.waitFor(() => expect(secondOnError).toBeDefined());

      authorizeCall.mockRejectedValue(refusal(HttpStatus.FORBIDDEN));
      secondOnError?.();
      await vi.waitFor(() => expect(close).toHaveBeenCalledTimes(2));

      const calls = authorizeCall.mock.calls.length;
      await vi.advanceTimersByTimeAsync(REARM_DELAY_MS * 10);
      expect(authorizeCall).toHaveBeenCalledTimes(calls);
      expect(subscribe).toHaveBeenCalledTimes(2);
    });

    it("gives up when the re-arm authorize is refused (no second attempt)", async () => {
      const { subscribe } = await denyOnce();
      authorizeCall.mockRejectedValue(refusal(HttpStatus.FORBIDDEN));

      await vi.advanceTimersByTimeAsync(REARM_DELAY_MS);
      await vi.waitFor(() => expect(authorizeCall).toHaveBeenCalledTimes(3));
      const calls = authorizeCall.mock.calls.length;

      await vi.advanceTimersByTimeAsync(REARM_DELAY_MS * 10);
      expect(authorizeCall).toHaveBeenCalledTimes(calls);
      expect(subscribe).toHaveBeenCalledTimes(1);
    });

    it("cancels the pending re-arm on unmount", async () => {
      const { subscribe, unmount } = await denyOnce();
      const calls = authorizeCall.mock.calls.length;

      unmount();
      await vi.advanceTimersByTimeAsync(REARM_DELAY_MS * 2);

      expect(authorizeCall).toHaveBeenCalledTimes(calls);
      expect(subscribe).toHaveBeenCalledTimes(1);
    });

    it("waits for the tab to become visible before re-arming", async () => {
      const { subscribe } = await denyOnce();
      setVisibility("hidden");
      const calls = authorizeCall.mock.calls.length;

      await vi.advanceTimersByTimeAsync(REARM_DELAY_MS);
      expect(authorizeCall).toHaveBeenCalledTimes(calls);

      setVisibility("visible");
      document.dispatchEvent(new Event("visibilitychange"));
      await vi.waitFor(() => expect(subscribe).toHaveBeenCalledTimes(2));
    });

    it("drops the visibility wait on unmount", async () => {
      const { subscribe, unmount } = await denyOnce();
      setVisibility("hidden");
      await vi.advanceTimersByTimeAsync(REARM_DELAY_MS);
      const calls = authorizeCall.mock.calls.length;

      unmount();
      setVisibility("visible");
      document.dispatchEvent(new Event("visibilitychange"));
      await vi.advanceTimersByTimeAsync(0);

      expect(authorizeCall).toHaveBeenCalledTimes(calls);
      expect(subscribe).toHaveBeenCalledTimes(1);
    });
  });
});
