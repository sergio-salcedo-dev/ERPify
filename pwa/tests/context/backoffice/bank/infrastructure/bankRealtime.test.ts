import { describe, expect, it } from "vitest";
import { Bank } from "@/context/backoffice/bank/domain/Bank";
import {
  bankTopics,
  parseBankRealtimeEvent,
} from "@/context/backoffice/bank/infrastructure/bankRealtime";
import type { ApiResponseBody } from "@/context/shared/http-client/infrastructure/apiContract.generated";
import { addressesOf } from "@/context/shared/real-time/domain/RealtimeTopic";

const primitives = {
  id: "0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a5b",
  name: "Acme Savings",
  shortName: "ACME",
  createdAt: "2026-01-01T00:00:00+00:00",
  updatedAt: "2026-01-02T00:00:00+00:00",
  accountCount: 0,
};

describe("bankTopics", () => {
  it("names the topics the authorize route answers, the detail with the bank's id", () => {
    const answer: ApiResponseBody<"backoffice_bank_realtime_authorize", 200> = {
      data: { collection: "urn:o:banks", detail: "urn:o:bank:{id}" },
    };

    expect(addressesOf(answer, [bankTopics.collection, bankTopics.detail(primitives.id)])).toEqual([
      "urn:o:banks",
      `urn:o:bank:${primitives.id}`,
    ]);
  });
});

describe("parseBankRealtimeEvent", () => {
  it("parses a created event into a Bank", () => {
    const event = parseBankRealtimeEvent({ type: "bank.created", bank: primitives });
    expect(event?.kind).toBe("created");
    if (event?.kind === "created") {
      expect(event.bank).toBeInstanceOf(Bank);
      expect(event.bank.id).toBe(primitives.id);
      expect(event.bank.name).toBe("Acme Savings");
    }
  });

  it("parses an updated event into a Bank", () => {
    const event = parseBankRealtimeEvent({ type: "bank.updated", bank: primitives });
    expect(event?.kind).toBe("updated");
    if (event?.kind === "updated") {
      expect(event.bank.shortName).toBe("ACME");
    }
  });

  it("parses a deleted event into an id", () => {
    expect(parseBankRealtimeEvent({ type: "bank.deleted", id: primitives.id })).toEqual({
      kind: "deleted",
      id: primitives.id,
    });
  });

  it("returns null for an unknown event type", () => {
    expect(parseBankRealtimeEvent({ type: "bank.archived", bank: primitives })).toBeNull();
  });

  it("returns null when the bank payload is malformed", () => {
    expect(
      parseBankRealtimeEvent({ type: "bank.created", bank: { id: primitives.id } }),
    ).toBeNull();
  });

  it("defaults accountCount to 0 when missing rather than dropping the event", () => {
    const { accountCount: _, ...withoutCount } = primitives;
    const created = parseBankRealtimeEvent({ type: "bank.created", bank: withoutCount });
    expect(created?.kind).toBe("created");
    if (created?.kind === "created") {
      expect(created.bank.accountCount).toBe(0);
    }
    const updated = parseBankRealtimeEvent({ type: "bank.updated", bank: withoutCount });
    expect(updated?.kind).toBe("updated");
    if (updated?.kind === "updated") {
      expect(updated.bank.accountCount).toBe(0);
    }
  });

  it("defaults a malformed accountCount (NaN, Infinity, negative, non-integer) to 0", () => {
    for (const bad of [Number.NaN, Number.POSITIVE_INFINITY, -1, 1.5]) {
      const event = parseBankRealtimeEvent({
        type: "bank.created",
        bank: { ...primitives, accountCount: bad },
      });
      expect(event?.kind).toBe("created");
      if (event?.kind === "created") {
        expect(event.bank.accountCount).toBe(0);
      }
    }
  });

  it("keeps logoImageId through parsing, for both created and updated rows", () => {
    const logoImageId = "0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a5c";
    for (const type of ["bank.created", "bank.updated"] as const) {
      const event = parseBankRealtimeEvent({ type, bank: { ...primitives, logoImageId } });
      expect(event?.kind).toBe(type === "bank.created" ? "created" : "updated");
      if (event && event.kind !== "deleted") {
        expect(event.bank.logoImageId).toBe(logoImageId);
      }
    }
  });

  it("turns an absent, null or non-string logoImageId into null rather than dropping the event", () => {
    for (const logoImageId of [undefined, null, 42, ""]) {
      const event = parseBankRealtimeEvent({
        type: "bank.updated",
        bank: { ...primitives, logoImageId },
      });
      expect(event?.kind).toBe("updated");
      if (event?.kind === "updated") {
        expect(event.bank.logoImageId).toBeNull();
      }
    }
  });

  it("still rejects a payload missing a core identity field", () => {
    const { id: _, ...withoutId } = primitives;
    expect(parseBankRealtimeEvent({ type: "bank.created", bank: withoutId })).toBeNull();
  });

  it("maps accountCount correctly from the event payload", () => {
    const event = parseBankRealtimeEvent({
      type: "bank.updated",
      bank: { ...primitives, accountCount: 7 },
    });
    expect(event?.kind).toBe("updated");
    if (event?.kind === "updated") {
      expect(event.bank.accountCount).toBe(7);
    }
  });

  it("returns null when the deleted id is missing", () => {
    expect(parseBankRealtimeEvent({ type: "bank.deleted" })).toBeNull();
  });

  it("returns null for non-object payloads", () => {
    expect(parseBankRealtimeEvent("nope")).toBeNull();
    expect(parseBankRealtimeEvent(null)).toBeNull();
    expect(parseBankRealtimeEvent(undefined)).toBeNull();
  });
});
