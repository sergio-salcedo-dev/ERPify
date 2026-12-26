import { inject, injectable } from "inversify";
import type { FileDownloader } from "@/context/shared/http-client/domain/FileDownloader";
import { API_ENDPOINTS } from "@/context/shared/http-client/infrastructure/ApiEndpoints";
import type {
  AuditExportFile,
  AuditExportOptions,
  AuditTimelineExporter,
  AuditTimelineQuery,
} from "../domain/AuditTimelineExporter";
import type { ApiSchemas } from "@/context/shared/http-client/infrastructure/apiContract.generated";
import { toTimelineParams } from "./toTimelineParams";

/**
 * The server reads every matching entry before it sends the first byte, and gives the whole export five minutes. A
 * little more than that, so a slow line is ended by the side that knows why.
 */
const EXPORT_TIMEOUT_MS = 310_000;

/** The one shape of name the route gives a file; anything else is not handed to the `download` attribute. */
const SERVER_NAME = /^attachment; filename="(audit-trail-\d{4}-\d{2}-\d{2}\.csv)"$/;

const FALLBACK_NAME = "audit-trail.csv";

/** HTTP adapter for {@link AuditTimelineExporter} over `GET /audit/timeline/export`. */
@injectable()
export class ApiAuditTimelineExporter implements AuditTimelineExporter {
  constructor(@inject("FileDownloader") private readonly downloader: FileDownloader) {}

  async export(
    query: AuditTimelineQuery,
    { separator, signal }: AuditExportOptions,
  ): Promise<AuditExportFile> {
    const params = toTimelineParams(query);
    params.append("separator", separator satisfies ApiSchemas["CsvSeparator"]);
    const { content, contentDisposition } = await this.downloader.download(
      `${API_ENDPOINTS.BACKOFFICE.AUDIT.TIMELINE_EXPORT}?${params.toString()}`,
      { timeoutMs: EXPORT_TIMEOUT_MS, signal },
    );
    return { name: SERVER_NAME.exec(contentDisposition ?? "")?.[1] ?? FALLBACK_NAME, content };
  }
}
