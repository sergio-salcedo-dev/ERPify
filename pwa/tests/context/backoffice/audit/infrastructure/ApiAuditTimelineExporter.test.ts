import { describe, expect, it, vi } from "vitest";
import { ApiAuditTimelineExporter } from "@/context/backoffice/audit/infrastructure/ApiAuditTimelineExporter";
import { CsvSeparator } from "@/context/backoffice/audit/domain/AuditTimelineExporter";
import type { FileDownloader } from "@/context/shared/http-client/domain/FileDownloader";
import { API_ENDPOINTS } from "@/context/shared/http-client/infrastructure/ApiEndpoints";
import { SortDirection } from "@/context/shared/search/domain/SortDirection";

const CONTENT = new Blob(["id\r\n"], { type: "text/csv" });

function downloaderNaming(contentDisposition: string | null): FileDownloader {
  return { download: vi.fn().mockResolvedValue({ content: CONTENT, contentDisposition }) };
}

const EVERYTHING = { filters: [], sort: null };
const COMMA = { separator: CsvSeparator.Comma };

describe("ApiAuditTimelineExporter", () => {
  it("asks for the timeline's own filters and order, and for no page", async () => {
    const downloader = downloaderNaming(null);
    const { signal } = new AbortController();

    await new ApiAuditTimelineExporter(downloader).export(
      {
        filters: [{ field: "level", operator: "eq", value: "security" }],
        sort: { field: "occurredOn", direction: SortDirection.ASC },
      },
      { separator: CsvSeparator.Semicolon, signal },
    );

    const [url, options] = vi.mocked(downloader.download).mock.calls[0];
    const [path, query] = url.split("?");
    expect(path).toBe(API_ENDPOINTS.BACKOFFICE.AUDIT.TIMELINE_EXPORT);
    expect(Object.fromEntries(new URLSearchParams(query))).toEqual({
      "filters[0][field]": "level",
      "filters[0][operator]": "eq",
      "filters[0][value]": "security",
      sort: "occurredOn",
      direction: "ASC",
      separator: "semicolon",
    });
    expect(options?.timeoutMs).toBeGreaterThan(300_000);
    expect(options?.signal).toBe(signal);
  });

  it("keeps the name the server gave the file", async () => {
    const exporter = new ApiAuditTimelineExporter(
      downloaderNaming('attachment; filename="audit-trail-2026-12-25.csv"'),
    );

    expect(await exporter.export(EVERYTHING, COMMA)).toEqual({
      name: "audit-trail-2026-12-25.csv",
      content: CONTENT,
    });
  });

  it.each([null, "attachment", 'attachment; filename="../../evil.exe"'])(
    "names the file itself when the header reads %s",
    async (contentDisposition) => {
      const exporter = new ApiAuditTimelineExporter(downloaderNaming(contentDisposition));

      expect((await exporter.export(EVERYTHING, COMMA)).name).toBe("audit-trail.csv");
    },
  );
});
