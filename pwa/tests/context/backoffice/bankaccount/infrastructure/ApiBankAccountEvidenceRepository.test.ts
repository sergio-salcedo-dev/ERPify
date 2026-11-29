import { describe, expect, it, vi } from "vitest";
import type { HttpClient } from "@/context/shared/http-client/domain/HttpClient";
import {
  ApiBankAccountEvidenceRepository,
  isEvidenceListResponse,
} from "@/context/backoffice/bankaccount/infrastructure/ApiBankAccountEvidenceRepository";

const ACCOUNT_ID = "0192aaaa-aaaa-7aaa-8aaa-000000000001";
const TARGET_ID = "0192aaaa-aaaa-7aaa-8aaa-000000000002";
const ITEM = {
  id: "0192cccc-cccc-7ccc-8ccc-000000000003",
  documentId: "0192bbbb-bbbb-7bbb-8bbb-000000000002",
  kind: "ownership-certificate",
  attachedAt: "2026-01-01T10:00:00Z",
  documentState: null,
  documentName: null,
  documentSizeBytes: null,
};

function httpClient(overrides: Partial<HttpClient> = {}): HttpClient {
  return {
    get: vi.fn().mockResolvedValue({ data: [ITEM] }),
    post: vi.fn().mockResolvedValue({ data: ITEM }),
    put: vi.fn(),
    patch: vi.fn(),
    putRaw: vi.fn(),
    delete: vi.fn(),
    ...overrides,
  };
}

describe("ApiBankAccountEvidenceRepository", () => {
  it("GETs the account's evidence", async () => {
    const client = httpClient();
    await expect(new ApiBankAccountEvidenceRepository(client).list(ACCOUNT_ID)).resolves.toEqual([
      ITEM,
    ]);
    expect(vi.mocked(client.get).mock.calls[0][0]).toBe(
      `/api/v1/backoffice/bank-accounts/${ACCOUNT_ID}/evidence`,
    );
  });

  it("POSTs exactly { documentId, kind }", async () => {
    const client = httpClient();
    await new ApiBankAccountEvidenceRepository(client).attach(
      ACCOUNT_ID,
      ITEM.documentId,
      "ownership-certificate",
    );
    const [url, body] = vi.mocked(client.post).mock.calls[0];
    expect(url).toBe(`/api/v1/backoffice/bank-accounts/${ACCOUNT_ID}/evidence`);
    expect(body).toStrictEqual({ documentId: ITEM.documentId, kind: "ownership-certificate" });
  });

  it("PATCHes one link by its id with the target account, reading no answer body", async () => {
    const client = httpClient({ patch: vi.fn().mockResolvedValue(undefined) });
    await new ApiBankAccountEvidenceRepository(client).move(ACCOUNT_ID, ITEM.id, TARGET_ID);
    expect(vi.mocked(client.patch).mock.calls[0]).toEqual([
      `/api/v1/backoffice/bank-accounts/${ACCOUNT_ID}/evidence/${ITEM.id}`,
      { bankAccountId: TARGET_ID },
    ]);
    expect(client.delete).not.toHaveBeenCalled();
  });

  it("encodes the link id in the path", async () => {
    const client = httpClient({ patch: vi.fn().mockResolvedValue(undefined) });
    await new ApiBankAccountEvidenceRepository(client).move(ACCOUNT_ID, "a/b", TARGET_ID);
    expect(vi.mocked(client.patch).mock.calls[0][0]).toBe(
      `/api/v1/backoffice/bank-accounts/${ACCOUNT_ID}/evidence/a%2Fb`,
    );
  });

  it("guards the listing's structure, refusing a malformed item", () => {
    expect(isEvidenceListResponse({ data: [ITEM] })).toBe(true);
    expect(isEvidenceListResponse({ data: [{ ...ITEM, documentState: "ready" }] })).toBe(true);
    expect(isEvidenceListResponse({ data: [{ ...ITEM, kind: 3 }] })).toBe(false);
    expect(isEvidenceListResponse({ data: [{ ...ITEM, documentSizeBytes: "3" }] })).toBe(false);
    const { attachedAt: _dropped, ...withoutAttachedAt } = ITEM;
    expect(isEvidenceListResponse({ data: [withoutAttachedAt] })).toBe(false);
    expect(isEvidenceListResponse({ data: ITEM })).toBe(false);
  });

  it("maps a kind or state this client does not know to null instead of failing the list", async () => {
    const client = httpClient({
      get: vi.fn().mockResolvedValue({
        data: [{ ...ITEM, kind: "passport", documentState: "archived" }, ITEM],
      }),
    });
    const items = await new ApiBankAccountEvidenceRepository(client).list(ACCOUNT_ID);
    expect(items).toHaveLength(2);
    expect(items[0]).toMatchObject({ kind: null, documentState: null });
    expect(items[1]).toMatchObject({ kind: "ownership-certificate" });
  });
});
