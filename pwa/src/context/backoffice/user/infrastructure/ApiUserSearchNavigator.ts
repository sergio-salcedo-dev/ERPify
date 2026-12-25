import { inject, injectable } from "inversify";
import { sameOriginPaginationLink } from "@/context/shared/search/infrastructure/sameOriginPaginationLink";
import type { HttpClient } from "@/context/shared/http-client/domain/HttpClient";
import type { ResourceSearchNavigator } from "@/context/shared/resource/domain/ResourceSearchNavigator";
import type { ResourceSearchPage } from "@/context/shared/resource/domain/CrudRepository";
import type { User } from "../domain/User";
import { isUserSearchResponse, toUserSearchPage } from "./ApiUserRepository";

/**
 * Infrastructure adapter for cursor-only navigation of the identity register: the
 * ONLY place that knows a pagination `link` is an HTTP URL. It forwards the
 * server-issued link VERBATIM — never parses it to extract a cursor or filters and
 * never rebuilds the request. The link is fetched as-is after a same-origin guard.
 */
@injectable()
export class ApiUserSearchNavigator implements ResourceSearchNavigator<User> {
  constructor(@inject("HttpClient") private readonly httpClient: HttpClient) {}

  async follow(link: string): Promise<ResourceSearchPage<User>> {
    const target = sameOriginPaginationLink(link);
    const response = await this.httpClient.get(target, isUserSearchResponse);
    return toUserSearchPage(response);
  }
}
