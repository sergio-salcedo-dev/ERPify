import { inject, injectable } from "inversify";
import type { FileDownloader } from "@/context/shared/http-client/domain/FileDownloader";
import { API_ENDPOINTS } from "@/context/shared/http-client/infrastructure/ApiEndpoints";
import type {
  AuditExportFile,
  AuditTimelineExporter,
  AuditTimelineQuery,
} from "../domain/AuditTimelineExporter";
import { toTimelineParams } from "./toTimelineParams";

/** The server reads every matching entry before it sends the first byte, and the largest file is several megabytes. */
const EXPORT_TIMEOUT_MS = 120_000;

/** The one shape of name the route gives a file; anything else is not handed to the `download` attribute. */
const SERVER_NAME = /^attachment; filename="(audit-trail-\d{4}-\d{2}-\d{2}\.csv)"$/;

const FALLBACK_NAME = "audit-trail.csv";

/** HTTP adapter for {@link AuditTimelineExporter} over `GET /audit/timeline/export`. */
@injectable()
export class ApiAuditTimelineExporter implements AuditTimelineExporter {
  constructor(@inject("FileDownloader") private readonly downloader: FileDownloader) {}

  async export(query: AuditTimelineQuery): Promise<AuditExportFile> {
    const { content, contentDisposition } = await this.downloader.download(
      `${API_ENDPOINTS.BACKOFFICE.AUDIT.TIMELINE_EXPORT}?${toTimelineParams(query).toString()}`,
      { timeoutMs: EXPORT_TIMEOUT_MS },
    );
    return { name: SERVER_NAME.exec(contentDisposition ?? "")?.[1] ?? FALLBACK_NAME, content };
  }
}
