"use client";

import { useEffect, useEffectEvent, useRef } from "react";
import { container } from "@/context/shared/dependency-injection/infrastructure/Container";
import type { HttpClient } from "@/context/shared/http-client/domain/HttpClient";
import { HttpError } from "@/context/shared/http-client/domain/HttpError";
import { HttpStatus } from "@/context/shared/http-client/domain/HttpStatus";
import { DepartureReason } from "@/context/shared/navigation/application/departure";
import { useDeparture } from "@/context/shared/navigation/application/useDeparture";
import { useHeldMove } from "@/context/shared/navigation/application/useHeldMove";
import type { TelemetryScope } from "@/context/shared/observability/domain/TelemetryScope";
import { telemetry } from "@/context/shared/observability/infrastructure";
import { addressesOf, type RealtimeTopic } from "@/context/shared/real-time/domain/RealtimeTopic";
import { mercureSubscriber } from "@/context/shared/real-time/infrastructure/BrowserMercureSubscriber";

export interface UseMercureRealtimeOptions<E> {
  /** The topics to subscribe to, by the names the authorize answer gives them. No-op when empty. */
  topics: readonly RealtimeTopic[];
  /** Entity-specific authorize endpoint: it mints the subscriber cookie and answers the topics' addresses. */
  authorizePath: string;
  /** Parses a raw event payload into a typed event, or null when unusable. */
  parse: (data: unknown) => E | null;
  /** Invoked with each parsed event. Always sees the latest closure. */
  onEvent: (event: E) => void;
  /**
   * Invoked whenever updates may have been missed: the stream re-opened after a drop, was opened
   * again, or opened late. Always once the stream is open, and never on the initial connect. Refetch here to reconcile.
   */
  onReconnect?: () => void;
  /**
   * Low-cardinality telemetry scope for this entity's feed, built with
   * `realtimeScope(entity)` (e.g. `realtimeScope("bank")` → "realtime:bank").
   */
  scope: TelemetryScope;
}

/**
 * Mints the subscriber cookie and answers the addresses of the topics, or null when the API gave none a
 * stream could be opened on. Goes through the injected `HttpClient` so a refusal arrives
 * as a typed `HttpError` whose `problem.status` the classification below can read, and so a
 * session-expiry 401 takes the same bounce to the login screen as every other call. Rejects
 * so the caller skips opening a doomed stream (the hub never delivers private topics without
 * a valid cookie).
 *
 * The client sends cookies under fetch's `same-origin` default rather than forcing `include`:
 * the hub, the API and the document share an origin by construction (`BrowserMercureSubscriber`
 * builds the stream URL off the same base), and every other authenticated call in the PWA
 * already relies on that. A genuinely cross-origin API would break the whole session, not just
 * this handshake.
 */
async function authorize(
  authorizePath: string,
  topics: readonly RealtimeTopic[],
): Promise<string[] | null> {
  const answer = await container.get<HttpClient>("HttpClient").get<unknown>(authorizePath);

  return addressesOf(answer, topics);
}

/**
 * A 401/403 is a stable authorization decision — an expired session or a revoked
 * permission — that no retry can change, so the stream must be abandoned rather than
 * re-authorized on every reconnect. Everything else (5xx, transport blip) is transient
 * and worth the debounced retry the subscriber already performs.
 */
function isTerminalDenial(error: unknown): boolean {
  if (!(error instanceof HttpError)) {
    return false;
  }

  return (
    error.problem.status === HttpStatus.UNAUTHORIZED ||
    error.problem.status === HttpStatus.FORBIDDEN
  );
}

/**
 * Delay before a feed with no stream asks again. Long on purpose: a terminal denial is a stable decision, retried
 * once to pick up a permission that came back, and an answer without topics is an API another version of which is
 * being deployed.
 */
export const REARM_DELAY_MS = 5 * 60 * 1000;

/** The least time between two attempts at a stream the hub refuses. */
export const REOPEN_PAUSE_MS = 30 * 1000;

/**
 * Subscribes to Mercure topics, authorizes (mints the subscriber cookie) before
 * opening the stream, and dispatches typed events to `onEvent`. Re-mints the
 * cookie on stream error so the EventSource's automatic reconnect stays
 * authorized, opens it again when the API answers other topics or the hub refused
 * it, and abandons it when that re-mint is refused for good.
 * Closed while the person goes on in another organization, whose feeds are not this page's, and opened again if the page
 * stays. Closed too on a page that waits, with something unsaved, to be loaded for the session the browser has now.
 * Reusable across every entity's realtime feed; failures are routed through
 * `telemetry` (never user-facing). No-op on the server and when `topics` is empty.
 */
export function useMercureRealtime<E>({
  topics,
  authorizePath,
  parse,
  onEvent,
  onReconnect,
  scope,
}: UseMercureRealtimeOptions<E>): void {
  // `topicsKey` keeps the EventSource open across unrelated re-renders; it
  // changes exactly when the topics asked for change.
  const topicsKey = JSON.stringify(topics);

  // Effect Events always see the latest `parse` / `onEvent` (and the `authorizePath`
  // / `scope` they close over) without being effect dependencies, so changing
  // handler identity each render never tears the stream — and `authorize()`
  // inside `refreshAuthorization` is never stale.
  const dispatch = useEffectEvent((data: unknown): void => {
    // A throwing `parse` / `onEvent` must never escape the EventSource message
    // handler as an unhandled error; route it through telemetry like the other
    // realtime failures (the seam is generic, so future entities may throw here).
    try {
      const event = parse(data);
      if (event === null) {
        // A well-formed message the entity parser doesn't recognise (unknown
        // type or a drifted payload shape) is unusable. Surface it for
        // diagnostics instead of dropping it without a trace, so a producer/
        // consumer contract drift is visible rather than silently stopping live
        // updates. (Unparseable JSON is reported one layer down in
        // BrowserMercureSubscriber.)
        telemetry.warn("unrecognized realtime payload", { scope });
        return;
      }
      onEvent(event);
    } catch (error) {
      telemetry.warn("event dispatch failed", { scope, cause: error });
    }
  });

  // Best-effort re-mint on reconnect; swallow + report, never throw. Answers "denied" when the
  // refusal is terminal, so the caller can drop a stream that will never be authorized again, and
  // null when the API answered no topics, which leaves the stream open on the ones it has.
  // The outcomes carry distinct messages: telemetry coalesces on (level, scope, message),
  // so sharing one would let a preceding transient failure swallow the report of a feed that
  // just went dead for good — the single diagnostic that matters here.
  const refreshAuthorization = useEffectEvent(
    async (topicList: readonly RealtimeTopic[]): Promise<string[] | null | "denied" | "failed"> => {
      try {
        const addresses = await authorize(authorizePath, topicList);
        if (addresses === null) {
          telemetry.warn("realtime answered no topics", { scope });
        }

        return addresses;
      } catch (error) {
        const terminal = isTerminalDenial(error);
        const message = terminal
          ? "realtime authorization revoked"
          : "subscriber-cookie refresh failed";
        telemetry.warn(message, { scope, cause: error });

        return terminal ? "denied" : "failed";
      }
    },
  );

  const handleReconnect = useEffectEvent((): void => {
    // Never the first connect; the caller reconciles missed updates. Optional.
    onReconnect?.();
  });

  const isChangingOrganization = useDeparture() === DepartureReason.ORGANIZATION_SWITCH;
  const isOfAnotherSession = useHeldMove();
  const isPaused = isChangingOrganization || isOfAnotherSession;
  const interrupted = useRef(false);

  useEffect(() => {
    if (isPaused) {
      interrupted.current = true;
      return;
    }
    const topicList = JSON.parse(topicsKey) as RealtimeTopic[];
    if (topicList.length === 0 || globalThis.window === undefined) {
      return;
    }

    const afterGap = interrupted.current;
    interrupted.current = false;

    let subscription: { close(): void } | undefined;
    let openAddresses: readonly string[] = [];
    let cancelled = false;
    let refreshing = false;
    let reArmed = false;
    let openedAt = 0;
    let reArmTimer: ReturnType<typeof setTimeout> | undefined;
    let removeVisibilityWait: (() => void) | undefined;

    // One attempt at a feed with no stream. A terminal denial is re-armed at most once per effect
    // lifetime, so it never loops: a second one leaves the feed abandoned until a remount or a
    // `topicsKey`/`authorizePath` change. An answer without topics and a transient failure are not
    // refusals and ask again without spending it. A hidden tab waits for visibility instead of
    // spending a request nobody can see, and cleanup cancels the timer and the visibility wait.
    const attemptReArm = async (): Promise<void> => {
      try {
        const addresses = await authorize(authorizePath, topicList);
        if (cancelled || subscription !== undefined) {
          return;
        }
        if (addresses === null) {
          waitForTopics();
          return;
        }
        openStream(addresses, true);
      } catch (error) {
        if (cancelled) {
          return;
        }
        if (isTerminalDenial(error)) {
          scheduleReArm();
        } else {
          attemptLater(REARM_DELAY_MS);
        }
        telemetry.warn("realtime re-arm failed", { scope, cause: error });
      }
    };

    const waitForTopics = (): void => {
      attemptLater(REARM_DELAY_MS);
      telemetry.warn("realtime answered no topics", { scope });
    };

    const scheduleReArm = (): void => {
      if (reArmed) {
        return;
      }
      reArmed = true;
      attemptLater(REARM_DELAY_MS);
    };

    // The hub refused the stream and the browser will not ask again: most often the cookie was gone
    // when it reconnected. At once the first time, paced when the hub goes on refusing.
    const handleRefusedStream = (): void => {
      if (cancelled || subscription === undefined) {
        return;
      }
      subscription.close();
      subscription = undefined;
      attemptLater(Math.max(0, openedAt + REOPEN_PAUSE_MS - Date.now()));
    };

    const attemptLater = (delay: number): void => {
      clearTimeout(reArmTimer);
      reArmTimer = setTimeout(() => {
        reArmTimer = undefined;
        if (cancelled) {
          return;
        }
        if (document.visibilityState === "hidden") {
          const onVisible = (): void => {
            if (document.visibilityState === "hidden") {
              return;
            }
            removeVisibilityWait?.();
            if (!cancelled) {
              void attemptReArm();
            }
          };
          document.addEventListener("visibilitychange", onVisible);
          removeVisibilityWait = (): void => {
            document.removeEventListener("visibilitychange", onVisible);
            removeVisibilityWait = undefined;
          };
          return;
        }
        void attemptReArm();
      }, delay);
    };

    // The transport reconnects on its own, so a refusal that stands would be re-authorized on
    // every retry, forever — a silent request loop against an endpoint that will keep saying no,
    // and an audited access denial each time. Closing the stream is the only way to stop that
    // reconnect: while the EventSource lives, its errors keep arriving. Dropping the handle
    // afterwards makes the close exactly-once.
    //
    // The guards, in order: a stream error can still arrive after cleanup (the handle is closed
    // but the callback is already queued), and authorizing then would both cost a doomed request
    // and let a 401 navigate a page the user has already left. `refreshing` keeps a re-mint that
    // outlives the transport's own error debounce from stacking a second one — and it is released
    // in `finally`, since a latched guard would freeze the feed in exactly the silent limbo this
    // whole path exists to end. `subscription` being unset means the stream is not open yet.
    const handleStreamError = (): void => {
      if (cancelled || refreshing || subscription === undefined) {
        return;
      }

      refreshing = true;
      void (async (): Promise<void> => {
        try {
          const answer = await refreshAuthorization(topicList);
          // The stream may have been refused, and given up, while this was asked.
          if (cancelled || subscription === undefined || answer === null || answer === "failed") {
            return;
          }
          if (answer === "denied") {
            subscription.close();
            subscription = undefined;
            scheduleReArm();
          } else if (JSON.stringify(answer) !== JSON.stringify(openAddresses)) {
            subscription.close();
            openStream(answer, true);
          }
        } catch {
          // Reporting the refusal is itself fallible (the telemetry singleton fans out to real
          // sinks). A throwing sink must not escape as an unhandled rejection, and it leaves the
          // refusal unclassified — so keep the stream and let the next error retry.
        } finally {
          refreshing = false;
        }
      })();
    };

    function openStream(addresses: readonly string[], afterGap: boolean): void {
      openAddresses = addresses;
      openedAt = Date.now();
      subscription = mercureSubscriber.subscribe(addresses, (data) => dispatch(data), {
        onError: handleStreamError,
        onRefused: handleRefusedStream,
        afterGap,
        onReconnect: () => handleReconnect(),
      });
    }

    void (async (): Promise<void> => {
      try {
        const addresses = await authorize(authorizePath, topicList);
        if (cancelled) {
          return;
        }
        if (addresses === null) {
          waitForTopics();
        } else {
          openStream(addresses, afterGap);
        }
      } catch (error) {
        // Best-effort: a missing cookie, an absent EventSource (SSR/test), or a
        // transient network error must never surface as an unhandled rejection.
        telemetry.warn("subscription skipped", { scope, cause: error });
      }
    })();

    return (): void => {
      cancelled = true;
      clearTimeout(reArmTimer);
      removeVisibilityWait?.();
      subscription?.close();
    };
    // `authorizePath` / `scope` are stable per call site, so this preserves the
    // "topicsKey is effectively the only trigger" behavior.
  }, [topicsKey, authorizePath, scope, isPaused]);
}
