import { buildSearchParams } from "@/context/shared/search/infrastructure";
import type { AuditTimelineQuery } from "../domain/AuditTimelineExporter";

/** The filters and the order as the API reads them, shared by the listing and the export of the same query. */
export function toTimelineParams({ filters, sort }: AuditTimelineQuery): URLSearchParams {
  const params = buildSearchParams(filters);
  if (sort) {
    params.append("sort", sort.field);
    // The API sort enum is uppercase (`ASC`/`DESC`); the PWA enum is lowercase.
    params.append("direction", sort.direction.toUpperCase());
  }
  return params;
}
