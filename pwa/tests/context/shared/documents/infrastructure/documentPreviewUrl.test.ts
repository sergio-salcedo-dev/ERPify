import { afterEach, describe, expect, it, vi } from "vitest";

import {
  documentPreviewPagePath,
  documentPreviewUrl,
  isPreviewable,
  LAST_PREVIEW_PAGE,
  previewPageOf,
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

describe("documentPreviewPagePath", () => {
  it("addresses the back-office preview page, with the page in the query past the first", () => {
    expect(documentPreviewPagePath(DOCUMENT_ID)).toBe(
      `/backoffice/documents/${DOCUMENT_ID}/preview`,
    );
    expect(documentPreviewPagePath(DOCUMENT_ID, 3)).toBe(
      `/backoffice/documents/${DOCUMENT_ID}/preview?page=3`,
    );
  });

  it("encodes the id, so a hostile one cannot leave the path", () => {
    expect(documentPreviewPagePath("../../login?next=//evil.example")).toBe(
      "/backoffice/documents/..%2F..%2Flogin%3Fnext%3D%2F%2Fevil.example/preview",
    );
  });

  it.each([0, LAST_PREVIEW_PAGE + 1, 1.5])("answers null for page %s", (page) => {
    expect(documentPreviewPagePath(DOCUMENT_ID, page)).toBeNull();
  });

  it.each([null, undefined, " "])("answers null when no id is held (%s)", (id) => {
    expect(documentPreviewPagePath(id)).toBeNull();
  });
});

describe("previewPageOf", () => {
  it.each([
    ["1", 1],
    ["7", 7],
    [String(LAST_PREVIEW_PAGE), LAST_PREVIEW_PAGE],
  ])("reads %s as page %i", (value, page) => {
    expect(previewPageOf(value)).toBe(page);
  });

  it.each([null, undefined, "", "0", "11", "01", "-1", "1.5", "two", "1e1", " 2"])(
    "falls back to the first page for %s",
    (value) => {
      expect(previewPageOf(value)).toBe(1);
    },
  );
});
