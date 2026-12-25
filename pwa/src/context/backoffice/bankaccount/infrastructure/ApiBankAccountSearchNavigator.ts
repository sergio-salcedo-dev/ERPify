import { inject, injectable } from "inversify";
import { sameOriginPaginationLink } from "@/context/shared/search/infrastructure/sameOriginPaginationLink";
import type { HttpClient } from "../../../shared/http-client/domain/HttpClient";
import type { BankAccountSearchNavigator } from "../application/BankAccountSearchNavigator";
import type { BankAccountSearchPage } from "../domain/BankAccountRepository";
import { isBankAccountSearchResponse, toBankAccountSearchPage } from "./ApiBankAccountRepository";

/**
 * Infrastructure adapter for {@link BankAccountSearchNavigator}: the ONLY place
 * that knows a pagination `link` is an HTTP URL. It forwards the server-issued
 * link VERBATIM — it never parses it to extract a cursor or filters and never
 * rebuilds the request. The link is fetched as-is after a same-origin/relative
 * guard.
 */
@injectable()
export class ApiBankAccountSearchNavigator implements BankAccountSearchNavigator {
  constructor(@inject("HttpClient") private readonly httpClient: HttpClient) {}

  async follow(link: string): Promise<BankAccountSearchPage> {
    const target = sameOriginPaginationLink(link);
    const response = await this.httpClient.get(target, isBankAccountSearchResponse);
    return toBankAccountSearchPage(response);
  }
}
