import { inject, injectable } from "inversify";
import { API_ENDPOINTS } from "@/context/shared/http-client/infrastructure/ApiEndpoints";
import type { ApiResponseBody } from "@/context/shared/http-client/infrastructure/apiContract.generated";
import type { Tolerant } from "@/context/shared/http-client/infrastructure/Tolerant";
import type { HttpClient } from "@/context/shared/http-client/domain/HttpClient";
import { buildSearchParams } from "@/context/shared/search/infrastructure";
import { WIRE_MAX_LIMIT } from "@/context/shared/search/domain";
import type { AuditEntry } from "../domain/AuditEntry";
import type {
  AuditTimelineCriteria,
  AuditTimelinePage,
  AuditTimelineRepository,
} from "../domain/AuditTimelineRepository";
import { readResourceErased } from "./resourceErasure";

type AuditTimelineBody = ApiResponseBody<"backoffice_audit_timeline_search", 200>;

/**
 * A row as the guard admits it: `resourceErased` may be absent — see {@link isAuditEntry} for why that one
 * field is tolerated and nothing else is.
 */
type AuditEntryWire = Tolerant<AuditTimelineBody["data"][number], "resourceErased">;

type AuditTimelineResponse = Omit<AuditTimelineBody, "data"> & { data: AuditEntryWire[] };

function isObjectRecord(value: unknown): value is Record<string, unknown> {
  return typeof value === "object" && value !== null;
}

function isStringOrNull(value: unknown): value is string | null {
  return value === null || typeof value === "string";
}

function isNumberOrNull(value: unknown): value is number | null {
  return value === null || typeof value === "number";
}

/**
 * Absent or a boolean — nothing else. The tolerance is for ABSENCE only: a field that is present
 * but not a boolean is drift and still rejects, because the value would then be READ as a state.
 */
function isOptionalBoolean(value: unknown): value is boolean | undefined {
  return value === undefined || typeof value === "boolean";
}

/**
 * Validates one timeline row. Every field is checked at the trust boundary so a contract drift
 * surfaces as a typed failure (MALFORMED_RESPONSE_ENVELOPE) instead of a silent mismap. `level` and
 * `actorType` are accepted as any string by design — the read model is forensic and never narrows
 * them to a closed set (an unknown token must still render, not break the investigation).
 *
 * `resourceErased` is the one field whose ABSENCE is tolerated, and the asymmetry is deliberate: it
 * identifies nothing, it only drives an "erased" badge and withholds the follow-resource pivot, so
 * a client running ahead of the API (or one meeting a rolled-back API) must not lose the entire
 * screen over it. **Missing reads as `true`, and the direction is the whole point.** Tolerating the
 * absence is what keeps the screen; defaulting it to `false` would spend that window treating every
 * pseudonym as a live identifier and offering the follow-resource pivot on it — the one outcome the
 * flag exists to prevent. `true` costs a window in which nothing is followable and every row reads
 * as erased: a loss of function, never a disclosure. Only absence is admitted; a corrupt value still
 * fails the envelope.
 */
function isAuditEntry(value: unknown): value is AuditEntryWire {
  return (
    isObjectRecord(value) &&
    typeof value.id === "string" &&
    typeof value.occurredOn === "string" &&
    typeof value.level === "string" &&
    typeof value.action === "string" &&
    typeof value.actorType === "string" &&
    isStringOrNull(value.actorId) &&
    isStringOrNull(value.correlationId) &&
    isStringOrNull(value.resourceType) &&
    isStringOrNull(value.resourceId) &&
    typeof value.actorErased === "boolean" &&
    isOptionalBoolean(value.resourceErased)
  );
}

/**
 * The adapter's trust boundary. Accepts ONLY the cursor-only envelope (`hasNext`/`hasPrev`/`count`/
 * `links`); a server still on a legacy page-based shape surfaces as a typed failure. Shared by the
 * query adapter and the navigation adapter ({@link ApiAuditTimelineNavigator}).
 */
export function isAuditTimelineResponse(value: unknown): value is AuditTimelineResponse {
  if (!isObjectRecord(value) || !Array.isArray(value.data)) {
    return false;
  }
  const { data, pagination } = value;
  if (!data.every(isAuditEntry) || !isObjectRecord(pagination)) {
    return false;
  }
  const { hasNext, hasPrev, count, links } = pagination;
  return (
    typeof hasNext === "boolean" &&
    typeof hasPrev === "boolean" &&
    isNumberOrNull(count) &&
    isObjectRecord(links) &&
    isStringOrNull(links.next) &&
    isStringOrNull(links.prev)
  );
}

/**
 * Maps a validated response to the domain page: the rows reconstructed to the exact `AuditEntry`
 * shape (dropping any stray field) plus the envelope carried through verbatim — the `links` are
 * server-composed and never rebuilt. Shared so the query and navigation adapters map identically.
 */
export function toAuditTimelinePage(response: AuditTimelineResponse): AuditTimelinePage {
  return {
    entries: response.data.map(toAuditEntry),
    hasNext: response.pagination.hasNext,
    hasPrev: response.pagination.hasPrev,
    count: response.pagination.count,
    links: response.pagination.links,
  };
}

function toAuditEntry(row: AuditEntryWire): AuditEntry {
  return {
    id: row.id,
    occurredOn: row.occurredOn,
    level: row.level,
    action: row.action,
    actorType: row.actorType,
    actorId: row.actorId,
    correlationId: row.correlationId,
    resourceType: row.resourceType,
    resourceId: row.resourceId,
    actorErased: row.actorErased,
    resourceErased: readResourceErased(row.resourceErased),
  };
}

/**
 * HTTP adapter for the read-only {@link AuditTimelineRepository} over `GET /audit/timeline`. Mirrors
 * the bank list adapter: the first page serializes filters + sort + limit and NEVER a cursor —
 * continuing a page is {@link ApiAuditTimelineNavigator.follow} on a server link (one navigation
 * authority: the envelope `links`).
 */
@injectable()
export class ApiAuditTimelineRepository implements AuditTimelineRepository {
  constructor(@inject("HttpClient") private readonly httpClient: HttpClient) {}

  async search(criteria: AuditTimelineCriteria): Promise<AuditTimelinePage> {
    const params = buildSearchParams(criteria.filters);
    if (criteria.sort) {
      params.append("sort", criteria.sort.field);
      // The API sort enum is uppercase (`ASC`/`DESC`); the PWA enum is lowercase.
      params.append("direction", criteria.sort.direction.toUpperCase());
    }
    // Clamp to the wire ceiling: the UI can never emit `limit > 100` (hard client
    // enforcement complementary to the backend 422). No `paginationMode` → the API
    // defaults to LIGHT (skips COUNT; `count` is null) — the timeline navigates by cursor.
    params.append("limit", String(Math.min(criteria.limit, WIRE_MAX_LIMIT)));

    const response = await this.httpClient.get(
      `${API_ENDPOINTS.BACKOFFICE.AUDIT.TIMELINE}?${params.toString()}`,
      isAuditTimelineResponse,
    );

    return toAuditTimelinePage(response);
  }
}
