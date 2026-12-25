import { inject, injectable } from "inversify";
import { sameOriginPaginationLink } from "@/context/shared/search/infrastructure/sameOriginPaginationLink";
import type { HttpClient } from "../../../shared/http-client/domain/HttpClient";
import type { BankSearchNavigator } from "../application/BankSearchNavigator";
import type { BankSearchPage } from "../domain/BankRepository";
import { isBankSearchResponse, toBankSearchPage } from "./ApiBankRepository";

/**
 * Infrastructure adapter for {@link BankSearchNavigator}: the ONLY place that
 * knows a pagination `link` is an HTTP URL. It forwards the server-issued link
 * VERBATIM (W11) — it never parses it to extract a cursor or filters and never
 * rebuilds the request (that decompose/recompose would be the W2/W9 violation;
 * the command/parse pattern belongs to the API server, not this client). The
 * link is fetched as-is after a same-origin/relative guard.
 */
@injectable()
export class ApiBankSearchNavigator implements BankSearchNavigator {
  constructor(@inject("HttpClient") private readonly httpClient: HttpClient) {}

  async follow(link: string): Promise<BankSearchPage> {
    const target = sameOriginPaginationLink(link);
    const response = await this.httpClient.get(target, isBankSearchResponse);
    return toBankSearchPage(response);
  }
}
