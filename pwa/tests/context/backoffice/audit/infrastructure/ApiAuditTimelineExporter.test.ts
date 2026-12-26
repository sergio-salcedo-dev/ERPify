import { describe, expect, it, vi } from "vitest";
import { ApiAuditTimelineExporter } from "@/context/backoffice/audit/infrastructure/ApiAuditTimelineExporter";
import type { FileDownloader } from "@/context/shared/http-client/domain/FileDownloader";
import { API_ENDPOINTS } from "@/context/shared/http-client/infrastructure/ApiEndpoints";
import { SortDirection } from "@/context/shared/search/domain/SortDirection";

const CONTENT = new Blob(["id\r\n"], { type: "text/csv" });

function downloaderNaming(contentDisposition: string | null): FileDownloader {
  return { download: vi.fn().mockResolvedValue({ content: CONTENT, contentDisposition }) };
}

const EVERYTHING = { filters: [], sort: null };

describe("ApiAuditTimelineExporter", () => {
  it("asks for the timeline's own filters and order, and for no page", async () => {
    const downloader = downloaderNaming(null);

    await new ApiAuditTimelineExporter(downloader).export({
      filters: [{ field: "level", operator: "eq", value: "security" }],
      sort: { field: "occurredOn", direction: SortDirection.ASC },
    });

    const [url, options] = vi.mocked(downloader.download).mock.calls[0];
    const [path, query] = url.split("?");
    expect(path).toBe(API_ENDPOINTS.BACKOFFICE.AUDIT.TIMELINE_EXPORT);
    expect(Object.fromEntries(new URLSearchParams(query))).toEqual({
      "filters[0][field]": "level",
      "filters[0][operator]": "eq",
      "filters[0][value]": "security",
      sort: "occurredOn",
      direction: "ASC",
    });
    expect(options?.timeoutMs).toBeGreaterThan(30_000);
  });

  it("keeps the name the server gave the file", async () => {
    const exporter = new ApiAuditTimelineExporter(
      downloaderNaming('attachment; filename="audit-trail-2026-12-25.csv"'),
    );

    expect(await exporter.export(EVERYTHING)).toEqual({
      name: "audit-trail-2026-12-25.csv",
      content: CONTENT,
    });
  });

  it.each([null, "attachment", 'attachment; filename="../../evil.exe"'])(
    "names the file itself when the header reads %s",
    async (contentDisposition) => {
      const exporter = new ApiAuditTimelineExporter(downloaderNaming(contentDisposition));

      expect((await exporter.export(EVERYTHING)).name).toBe("audit-trail.csv");
    },
  );
});
