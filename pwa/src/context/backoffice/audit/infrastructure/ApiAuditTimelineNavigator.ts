import { inject, injectable } from "inversify";
import { safeHref } from "@/context/shared/navigation/domain/safeHref";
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
   * A server-composed pagination link is ALWAYS a path-absolute, same-origin relative URL. Reject
   * anything else — an absolute URL, a protocol-relative `//host`, or a dangerous scheme — before
   * navigating. `safeHref` strips the script-bearing schemes; the leading-slash and origin checks
   * add the same-origin guarantee `safeHref` does not cover, and the path check keeps the request
   * on the timeline route.
   */
  private assertSameOriginRelative(link: string): string {
    const safe = safeHref(link, "");
    if (safe === "" || !safe.startsWith("/") || safe.startsWith("//")) {
      throw new Error("Refusing to follow a non-relative pagination link.");
    }
    const sentinel = "https://pagination.invalid";
    const target = new URL(safe, sentinel);
    if (target.origin !== sentinel) {
      throw new Error("Refusing to follow a cross-origin pagination link.");
    }
    // The timeline's pages are pages of the timeline: a same-origin link to any other path would
    // spend the session's credentials on a request this port never meant to make.
    if (target.pathname !== API_ENDPOINTS.BACKOFFICE.AUDIT.TIMELINE) {
      throw new Error("Refusing to follow a pagination link that leaves the audit timeline.");
    }
    return safe;
  }
}
