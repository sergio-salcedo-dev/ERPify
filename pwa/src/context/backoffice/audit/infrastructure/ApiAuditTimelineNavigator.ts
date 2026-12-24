import { inject, injectable } from "inversify";
import { sameOriginPaginationLink } from "@/context/shared/search/infrastructure/sameOriginPaginationLink";
import type { HttpClient } from "@/context/shared/http-client/domain/HttpClient";
import type { AuditTimelineNavigator, AuditTimelinePage } from "../domain/AuditTimelineRepository";
import { isAuditTimelineResponse, toAuditTimelinePage } from "./ApiAuditTimelineRepository";

/**
 * Infrastructure adapter for {@link AuditTimelineNavigator}: the ONLY place that knows a pagination
 * `link` is an HTTP URL. It forwards the server-issued link VERBATIM — it never parses it to extract
 * a cursor or filters and never rebuilds the request. The link is fetched as-is after a same-origin/
 * relative guard, so a tampered or buggy link can never become an open-redirect.
 */
@injectable()
export class ApiAuditTimelineNavigator implements AuditTimelineNavigator {
  constructor(@inject("HttpClient") private readonly httpClient: HttpClient) {}

  async follow(link: string): Promise<AuditTimelinePage> {
    const target = sameOriginPaginationLink(link);
    const response = await this.httpClient.get(target, isAuditTimelineResponse);
    return toAuditTimelinePage(response);
  }
}
