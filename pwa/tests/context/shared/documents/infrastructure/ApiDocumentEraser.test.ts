import { describe, expect, it, vi } from "vitest";
import type { HttpClient } from "@/context/shared/http-client/domain/HttpClient";
import { HttpError } from "@/context/shared/http-client/domain/HttpError";
import { ErasureReason } from "@/context/shared/documents/domain/DocumentEraser";
import { ApiDocumentEraser } from "@/context/shared/documents/infrastructure/ApiDocumentEraser";

const DOCUMENT_ID = "0192bbbb-bbbb-7bbb-8bbb-000000000001";

function httpClient(overrides: Partial<HttpClient> = {}): HttpClient {
  return {
    get: vi.fn(),
    post: vi.fn().mockResolvedValue({ data: { id: DOCUMENT_ID, state: "erased" } }),
    put: vi.fn(),
    patch: vi.fn(),
    putRaw: vi.fn(),
    delete: vi.fn(),
    ...overrides,
  };
}

describe("ApiDocumentEraser", () => {
  it("POSTs the reason and the current password in the body, never the URL", async () => {
    const client = httpClient();
    await new ApiDocumentEraser(client).erase(DOCUMENT_ID, ErasureReason.UPLOADED_IN_ERROR, {
      currentPassword: "s3cret-pass",
    });
    const [url, body] = vi.mocked(client.post).mock.calls[0];
    expect(url).toBe(`/api/v1/documents/${DOCUMENT_ID}/erase`);
    expect(url).not.toContain("s3cret-pass");
    expect(body).toEqual({ reason: "uploaded_in_error", currentPassword: "s3cret-pass" });
  });

  it("encodes the document id in the path", async () => {
    const client = httpClient();
    await new ApiDocumentEraser(client).erase("a/b", ErasureReason.UPLOADED_IN_ERROR, {
      currentPassword: "p",
    });
    expect(vi.mocked(client.post).mock.calls[0][0]).toBe("/api/v1/documents/a%2Fb/erase");
  });

  it("treats a success whose body cannot be read as the erasure it is", async () => {
    const unreadable = new HttpError({
      type: "malformed-response-envelope",
      title: "t",
      status: 200,
      instance: "i",
      "correlation-id": "c",
    });
    const client = httpClient({ post: vi.fn().mockRejectedValue(unreadable) });
    await expect(
      new ApiDocumentEraser(client).erase(DOCUMENT_ID, ErasureReason.UPLOADED_IN_ERROR, {
        currentPassword: "p",
      }),
    ).resolves.toBeUndefined();
  });

  it("propagates a refusal as the transport's HttpError", async () => {
    const refusal = new HttpError({
      type: "erasure-ledger-unavailable",
      title: "t",
      status: 503,
      instance: "i",
      "correlation-id": "c",
    });
    const client = httpClient({ post: vi.fn().mockRejectedValue(refusal) });
    await expect(
      new ApiDocumentEraser(client).erase(DOCUMENT_ID, ErasureReason.UPLOADED_IN_ERROR, {
        currentPassword: "p",
      }),
    ).rejects.toBe(refusal);
  });
});
