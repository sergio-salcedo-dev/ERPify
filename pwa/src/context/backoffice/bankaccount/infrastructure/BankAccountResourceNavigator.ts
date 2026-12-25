import { inject, injectable } from "inversify";
import { sameOriginPaginationLink } from "@/context/shared/search/infrastructure/sameOriginPaginationLink";
import type { HttpClient } from "@/context/shared/http-client/domain/HttpClient";
import type { ResourceSearchPage } from "@/context/shared/resource/domain/CrudRepository";
import type { ResourceSearchNavigator } from "@/context/shared/resource/domain/ResourceSearchNavigator";
import type { BankAccountCollectionRow } from "../domain/BankAccountCollectionRow";
import {
  isBankAccountCollectionResponse,
  toBankAccountCollectionPage,
} from "./ApiBankAccountRepository";
import { toResourcePage } from "./bankAccountResourcePage";

/**
 * Cursor-only navigation for the global `/bank-accounts` collection, implementing
 * the shared {@link ResourceSearchNavigator} the `useResourceList` toolkit
 * consumes (`follow` → `{ items }`). It is the ONLY place that knows a pagination
 * `link` is an HTTP URL: it forwards the server-issued link VERBATIM — never
 * parsing it to extract a cursor or filters, never rebuilding the request — after
 * a same-origin/relative guard, then remaps the collection page to `{ items }`.
 * Errors propagate untouched.
 */
@injectable()
export class BankAccountResourceNavigator implements ResourceSearchNavigator<BankAccountCollectionRow> {
  constructor(@inject("HttpClient") private readonly httpClient: HttpClient) {}

  async follow(link: string): Promise<ResourceSearchPage<BankAccountCollectionRow>> {
    const target = sameOriginPaginationLink(link);
    const response = await this.httpClient.get(target, isBankAccountCollectionResponse);
    return toResourcePage(toBankAccountCollectionPage(response));
  }
}
