import { inject, injectable } from "inversify";
import { sameOriginPaginationLink } from "@/context/shared/search/infrastructure/sameOriginPaginationLink";
import type { HttpClient } from "@/context/shared/http-client/domain/HttpClient";
import { API_ENDPOINTS } from "@/context/shared/http-client/infrastructure/ApiEndpoints";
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
    const target = this.assertSameOriginRelative(link);
    const response = await this.httpClient.get(target, isAuditTimelineResponse);
    return toAuditTimelinePage(response);
  }

  /**
   * The shared guard proves the link is a path-absolute URL on this origin; the path check then keeps
   * the request on the timeline route.
   */
  private assertSameOriginRelative(link: string): string {
    const safe = sameOriginPaginationLink(link);
    // The timeline's pages are pages of the timeline: a same-origin link to any other path would
    // spend the session's credentials on a request this port never meant to make.
    if (
      new URL(safe, "https://pagination.invalid").pathname !==
      API_ENDPOINTS.BACKOFFICE.AUDIT.TIMELINE
    ) {
      throw new Error("Refusing to follow a pagination link that leaves the audit timeline.");
    }
    return safe;
  }
}
