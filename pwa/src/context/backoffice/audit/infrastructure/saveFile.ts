import type { AuditExportFile } from "../domain/AuditTimelineExporter";

/** Long enough for any browser to have taken the bytes: the click only queues the download. */
const RELEASE_AFTER_MS = 60_000;

/** Hands a file to the browser's own download, through a link that exists only for the click. */
export function saveFile({ name, content }: AuditExportFile): void {
  const url = URL.createObjectURL(content);
  const link = document.createElement("a");
  link.href = url;
  link.download = name;
  link.hidden = true;
  document.body.appendChild(link);
  link.click();
  link.remove();
  setTimeout(() => URL.revokeObjectURL(url), RELEASE_AFTER_MS);
}
