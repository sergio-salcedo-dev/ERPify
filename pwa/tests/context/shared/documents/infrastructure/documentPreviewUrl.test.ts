import { afterEach, describe, expect, it, vi } from "vitest";

import {
  documentPreviewUrl,
  isPreviewable,
  LAST_PREVIEW_PAGE,
} from "@/context/shared/documents/infrastructure/documentPreviewUrl";

const DOCUMENT_ID = "0190e9c2-7b5a-7d40-9c8f-2f9b5d3e1c01";

describe("documentPreviewUrl", () => {
  afterEach(() => {
    vi.unstubAllEnvs();
  });

  it("links the first page by default and any previewed page on request", () => {
    expect(documentPreviewUrl(DOCUMENT_ID)).toBe(`/api/v1/documents/${DOCUMENT_ID}/preview/1`);
    expect(documentPreviewUrl(DOCUMENT_ID, LAST_PREVIEW_PAGE)).toBe(
      `/api/v1/documents/${DOCUMENT_ID}/preview/${LAST_PREVIEW_PAGE}`,
    );
  });

  it("prefixes the configured API base without doubling its slash", () => {
    vi.stubEnv("NEXT_PUBLIC_API_BASE_URL", "https://erp.example/");
    expect(documentPreviewUrl(DOCUMENT_ID)).toBe(
      `https://erp.example/api/v1/documents/${DOCUMENT_ID}/preview/1`,
    );
  });

  it("encodes the id, so a hostile one cannot leave the path", () => {
    expect(documentPreviewUrl("../../me?x=1#y")).toBe(
      "/api/v1/documents/..%2F..%2Fme%3Fx%3D1%23y/preview/1",
    );
  });

  it.each([0, -1, LAST_PREVIEW_PAGE + 1, 1.5, Number.NaN, Number.POSITIVE_INFINITY])(
    "answers null for page %s, which the API has no preview for",
    (page) => {
      expect(documentPreviewUrl(DOCUMENT_ID, page)).toBeNull();
    },
  );

  it.each([null, undefined, "", "   "])("answers null when no id is held (%s)", (id) => {
    expect(documentPreviewUrl(id)).toBeNull();
  });

  it("answers null when the composed URL is not safe to navigate to", () => {
    vi.stubEnv("NEXT_PUBLIC_API_BASE_URL", "javascript:alert(1)//");
    expect(documentPreviewUrl(DOCUMENT_ID)).toBeNull();
  });
});

describe("isPreviewable", () => {
  it.each(["certificate.pdf", "CERTIFICATE.PDF", " spaced.pdf "])(
    "offers a preview for %s",
    (name) => {
      expect(isPreviewable(name)).toBe(true);
    },
  );

  it.each([null, undefined, "", "scan.png", "pdf", "certificate.pdf.exe", "certificate.pdfx"])(
    "offers none for %s",
    (name) => {
      expect(isPreviewable(name)).toBe(false);
    },
  );
});
