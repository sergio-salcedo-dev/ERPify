import { describe, expect, it, vi } from "vitest";
import {
  ApiAuditEventDetailRepository,
  isAuditEventDetailResponse,
} from "@/context/backoffice/audit/infrastructure/ApiAuditEventDetailRepository";
import type { HttpClient } from "@/context/shared/http-client/domain/HttpClient";

const DETAIL = {
  id: "019f0691-2b5b-731e-9509-3470576159d6",
  occurredOn: "2026-06-27T00:53:24.955168+00:00",
  level: "change",
  action: "BANK_UPDATED",
  actorType: "anonymous",
  actorId: null,
  correlationId: "019f0691-2aeb-7377-ba2d-1c9666c9ab90",
  resourceType: "Bank",
  resourceId: "019f0360-f3a4-7864-b0cc-0d41a56bf855",
  actorErased: false,
  resourceErased: false,
  metadata: { changes: { name: { old: "BBVA", new: "BBVA España" } } },
};

function httpClientReturning(response: unknown): HttpClient {
  return {
    get: vi.fn().mockResolvedValue(response),
    post: vi.fn(),
    put: vi.fn(),
    patch: vi.fn(),
    putRaw: vi.fn(),
    delete: vi.fn(),
  };
}

describe("ApiAuditEventDetailRepository.findById", () => {
  it("requests the event-detail resource for the id and maps the decoded diff", async () => {
    const httpClient = httpClientReturning({ data: DETAIL });
    const detail = await new ApiAuditEventDetailRepository(httpClient).findById(DETAIL.id);

    expect(vi.mocked(httpClient.get).mock.calls[0][0]).toBe(
      `/api/v1/backoffice/audit/events/${DETAIL.id}`,
    );
    expect(detail.action).toBe("BANK_UPDATED");
    expect(detail.metadata.changes).toEqual({ name: { old: "BBVA", new: "BBVA España" } });
  });

  it("drops an operation this client cannot place from the mapped metadata", async () => {
    // The domain prescribes "unknown, never a fourth kind" for an operation this side cannot place, and
    // the snapshot header already renders silence for a row that carries none. A fourth kind therefore
    // has to reach that same silence.
    //
    // This pins the MAPPING half only. `httpClientReturning` stubs `get` without running the validator it
    // is handed, so nothing here exercises the envelope guard; that the guard no longer REJECTS such a row
    // is pinned by the `isAuditEventDetailResponse` assertions below, and both halves are needed — dropping
    // the value without admitting the row would still lose the whole event.
    const httpClient = httpClientReturning({
      data: { ...DETAIL, metadata: { ...DETAIL.metadata, operation: "RESTORED" } },
    });

    const detail = await new ApiAuditEventDetailRepository(httpClient).findById(DETAIL.id);

    expect(detail.metadata.operation).toBeUndefined();
    expect(detail.metadata.changes).toEqual({ name: { old: "BBVA", new: "BBVA España" } });
  });

  it("maps a well-formed operation through to the domain shape", async () => {
    const httpClient = httpClientReturning({
      data: { ...DETAIL, metadata: { ...DETAIL.metadata, operation: "UPDATED" } },
    });
    const detail = await new ApiAuditEventDetailRepository(httpClient).findById(DETAIL.id);

    expect(detail.metadata.operation).toBe("UPDATED");
  });

  it("reconstructs the exact shape, dropping a stray field on the row and inside a change", async () => {
    const httpClient = httpClientReturning({
      data: {
        ...DETAIL,
        stray: "drop me",
        metadata: { changes: { name: { old: "BBVA", new: "BBVA España", note: "drop me too" } } },
      },
    });
    const detail = await new ApiAuditEventDetailRepository(httpClient).findById(DETAIL.id);

    expect(detail).not.toHaveProperty("stray");
    expect(detail.metadata.changes?.name).toEqual({ old: "BBVA", new: "BBVA España" });
    expect(detail.metadata.changes?.name).not.toHaveProperty("note");
  });
});

describe("ApiAuditEventDetailRepository response guard", () => {
  it("accepts a well-formed detail and rejects drift", () => {
    expect(isAuditEventDetailResponse({ data: DETAIL })).toBe(true);

    // A row an erasure anonymised carries no correlation id; a missing one is still drift.
    expect(isAuditEventDetailResponse({ data: { ...DETAIL, correlationId: null } })).toBe(true);
    expect(isAuditEventDetailResponse({ data: { ...DETAIL, correlationId: undefined } })).toBe(
      false,
    );

    // A non-change row carries an empty/diff-less metadata object — still valid (the diff is optional).
    expect(
      isAuditEventDetailResponse({ data: { ...DETAIL, level: "activity", metadata: {} } }),
    ).toBe(true);
    // Added/removed sides are real nulls (a CREATE/DELETE snapshot).
    expect(
      isAuditEventDetailResponse({
        data: { ...DETAIL, metadata: { changes: { name: { old: null, new: "BBVA" } } } },
      }),
    ).toBe(true);
    // Scalar diff values: number/boolean are accepted.
    expect(
      isAuditEventDetailResponse({
        data: {
          ...DETAIL,
          metadata: {
            changes: { accountCount: { old: 1, new: 2 }, active: { old: false, new: true } },
          },
        },
      }),
    ).toBe(true);
    // An unknown level/actorType token still passes — the read model never narrows them.
    expect(
      isAuditEventDetailResponse({ data: { ...DETAIL, level: "wat", actorType: "robot" } }),
    ).toBe(true);
    // A well-formed operation, sibling to changes, is accepted.
    expect(
      isAuditEventDetailResponse({
        data: { ...DETAIL, metadata: { ...DETAIL.metadata, operation: "UPDATED" } },
      }),
    ).toBe(true);
    // An empty diff — a write whose every field was discarded — is still a MAP on the wire: the API
    // guarantees `"changes":{}` for it, and this is the shape that must keep validating.
    expect(
      isAuditEventDetailResponse({
        data: { ...DETAIL, metadata: { changes: {}, operation: "UPDATED" } },
      }),
    ).toBe(true);
    // A row with no diff still validates a legitimate operation on its own.
    expect(
      isAuditEventDetailResponse({ data: { ...DETAIL, metadata: { operation: "CREATED" } } }),
    ).toBe(true);

    // The bare row — every real response is wrapped in `data` — must be rejected, not just accepted
    // as an accidental synonym: this is the exact shape `GET /audit/events/{id}` never sends and the
    // one this guard used to accept, which left `detail` silently null against the real API.
    expect(isAuditEventDetailResponse(DETAIL)).toBe(false);

    // Drift: metadata missing / not an object.
    const { metadata: _m, ...withoutMetadata } = DETAIL;
    void _m;
    expect(isAuditEventDetailResponse({ data: withoutMetadata })).toBe(false);
    expect(isAuditEventDetailResponse({ data: { ...DETAIL, metadata: "nope" } })).toBe(false);
    // An empty ARRAY, which is what an entry carrying no metadata looked like on the wire until the
    // API wrapped the field so it serializes as `{}`. It stays refused on purpose: the field's
    // contract is a map, and accepting `[]` here would make the client the place that hides a
    // contract drift rather than the place that reports it.
    expect(isAuditEventDetailResponse({ data: { ...DETAIL, metadata: [] } })).toBe(false);
    // The same holds one level down: `changes` is a map, so an empty ARRAY there is drift too.
    expect(isAuditEventDetailResponse({ data: { ...DETAIL, metadata: { changes: [] } } })).toBe(
      false,
    );
    // Drift: a change side is an object, not a scalar/null.
    expect(
      isAuditEventDetailResponse({
        data: {
          ...DETAIL,
          metadata: { changes: { name: { old: "BBVA", new: { nested: true } } } },
        },
      }),
    ).toBe(false);
    // Drift: a change is missing a side.
    expect(
      isAuditEventDetailResponse({
        data: { ...DETAIL, metadata: { changes: { name: { old: "BBVA" } } } },
      }),
    ).toBe(false);
    // NOT drift: `operation` is an enum the API owns, so a release adding a fourth kind reaches this
    // client before the client knows its name. Rejecting the envelope would lose the whole event — diff
    // included — over a value the UI does not need, so an unplaceable operation validates and is dropped
    // downstream instead. Both shapes it can arrive in are admitted.
    expect(
      isAuditEventDetailResponse({
        data: { ...DETAIL, metadata: { ...DETAIL.metadata, operation: "RESTORED" } },
      }),
    ).toBe(true);
    expect(isAuditEventDetailResponse({ data: { ...DETAIL, metadata: { operation: 1 } } })).toBe(
      true,
    );
    // Drift: slim-field type mismatches.
    expect(isAuditEventDetailResponse({ data: { ...DETAIL, id: 1 } })).toBe(false);
    expect(isAuditEventDetailResponse({ data: { ...DETAIL, actorErased: "false" } })).toBe(false);
    expect(isAuditEventDetailResponse({ data: { ...DETAIL, resourceErased: "false" } })).toBe(
      false,
    );
    expect(isAuditEventDetailResponse({ data: null })).toBe(false);
    // Drift: the envelope key itself is missing or misnamed — the shape most likely to appear if the
    // backend's envelope contract shifts again.
    expect(isAuditEventDetailResponse({})).toBe(false);
    expect(isAuditEventDetailResponse({ result: DETAIL })).toBe(false);
    expect(isAuditEventDetailResponse(null)).toBe(false);
    expect(isAuditEventDetailResponse(undefined)).toBe(false);
  });
});

/**
 * The API withholds the content of a `changes` that is not a map but keeps its shape: a scalar arrives as
 * {@link WITHHELD}, a non-empty list as a list of the same length holding only it, `null` as `null`. A `null`
 * or a scalar carries no `{old, new}` pair, so it degrades to an unreadable diff rather than losing the whole
 * event — which is also how a map on a row whose level is not `change` arrives: as the marker alone. A list or a malformed map is a diff builder that lost its field names, so it stays drift and still
 * rejects (reasoning: `docs/adr/audit-activity-log.md`, D4).
 */
describe("ApiAuditEventDetailRepository null/scalar changes", () => {
  /** What the API serves in place of each value of a `changes` that is not a map. */
  const WITHHELD = "[unsealed value withheld]";
  const CORRUPT_CHANGES = [null, WITHHELD, "x", "", 7, 0, 1.5, true, false];

  it.each(CORRUPT_CHANGES)("admits a row whose changes is %j", (changes) => {
    expect(
      isAuditEventDetailResponse({
        data: { ...DETAIL, metadata: { changes, operation: "UPDATED" } },
      }),
    ).toBe(true);
  });

  it.each(CORRUPT_CHANGES)(
    "maps a changes of %j to an unreadable diff, keeping its siblings",
    async (changes) => {
      const httpClient = httpClientReturning({
        data: { ...DETAIL, metadata: { changes, operation: "UPDATED", source: "import" } },
      });

      const detail = await new ApiAuditEventDetailRepository(httpClient).findById(DETAIL.id);

      expect(detail.metadata).not.toHaveProperty("changes");
      expect(detail.changesUnreadable).toBe(true);
      expect(detail.metadata.operation).toBe("UPDATED");
      expect(detail.metadata.source).toBe("import");
    },
  );

  it.each([
    ["a valid diff", { changes: { name: { old: "a", new: "b" } } }],
    ["an empty diff", { changes: {} }],
    ["no changes key", { operation: "UPDATED" }],
  ])("does not flag %s as unreadable", async (_label, metadata) => {
    const httpClient = httpClientReturning({ data: { ...DETAIL, metadata } });

    const detail = await new ApiAuditEventDetailRepository(httpClient).findById(DETAIL.id);

    expect(detail).not.toHaveProperty("changesUnreadable");
  });

  it.each([
    [[]],
    [[1]],
    [[WITHHELD, WITHHELD]],
    [[{ old: "a", new: "b" }]],
    [{ name: { old: "a" } }],
  ])("still rejects a changes shaped like a list or a malformed map (%j)", (changes) => {
    expect(isAuditEventDetailResponse({ data: { ...DETAIL, metadata: { changes } } })).toBe(false);
  });
});

/**
 * The detail guard mirrors the timeline's tolerance on the one presentational field: `resourceErased`
 * may be absent, because losing the whole event — diff included — over a badge is the wrong failure.
 * Four states, separated: missing is valid and reads as `true` — the safe direction, mirroring the
 * timeline — `false`/`true` are valid, anything else is drift and still rejects.
 */
describe("ApiAuditEventDetailRepository resourceErased tolerance", () => {
  /** The row as an API that does not publish the flag would send it: the key is absent, not null. */
  function rowWithoutTheFlag(): Record<string, unknown> {
    const row: Record<string, unknown> = { ...DETAIL };
    delete row.resourceErased;
    return row;
  }

  it("admits a row that omits the flag", () => {
    expect(isAuditEventDetailResponse({ data: rowWithoutTheFlag() })).toBe(true);
  });

  it("reads an omitted flag as erased, the safe direction, rather than as absent", async () => {
    // The direction is the assertion. `false` would answer the privacy question with the permissive
    // value and offer the follow-resource pivot on a pseudonym; the sibling `actorErased` on this
    // same payload rejects an absent value outright.
    const httpClient = httpClientReturning({ data: rowWithoutTheFlag() });

    const detail = await new ApiAuditEventDetailRepository(httpClient).findById(DETAIL.id);

    expect(detail.resourceErased).toBe(true);
  });

  it.each([false, true])("admits and carries through the flag when present (%s)", async (flag) => {
    expect(isAuditEventDetailResponse({ data: { ...DETAIL, resourceErased: flag } })).toBe(true);

    const httpClient = httpClientReturning({ data: { ...DETAIL, resourceErased: flag } });
    const detail = await new ApiAuditEventDetailRepository(httpClient).findById(DETAIL.id);

    expect(detail.resourceErased).toBe(flag);
  });

  // Absence is tolerated; corruption is not. A present non-boolean would be READ as a state.
  it.each([
    { label: 'the string "false"', flag: "false" as unknown },
    { label: "null", flag: null as unknown },
    { label: "a number", flag: 42 as unknown },
  ])("rejects the envelope when the flag is $label", ({ flag }) => {
    expect(isAuditEventDetailResponse({ data: { ...DETAIL, resourceErased: flag } })).toBe(false);
  });
});
