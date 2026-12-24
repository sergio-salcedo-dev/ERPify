import { inject, injectable } from "inversify";
import { API_ENDPOINTS } from "@/context/shared/http-client/infrastructure/ApiEndpoints";
import type { HttpClient } from "@/context/shared/http-client/domain/HttpClient";
import type { ApiResponseBody } from "@/context/shared/http-client/infrastructure/apiContract.generated";
import type { Role } from "@/context/shared/access/domain/Role";
import type { UserStatus } from "@/context/shared/access/domain/UserStatus";
import { WIRE_MAX_LIMIT, type PageEnvelope } from "@/context/shared/search/domain";
import { sameOriginPaginationLink } from "@/context/shared/search/infrastructure/sameOriginPaginationLink";
import type { Organization } from "../domain/Organization";
import type { OrganizationMember } from "../domain/OrganizationMember";
import type {
  OrganizationMemberPage,
  OrganizationRepository,
} from "../domain/OrganizationRepository";

// The wire shapes are the generated contract's, so a member the API renames or drops stops this file
// compiling instead of failing a guard at runtime.
type OrganizationResponse = ApiResponseBody<"organization_get", 200>;
type OrganizationMembersResponse = ApiResponseBody<"organization_member_search", 200>;
type OrganizationMemberRow = OrganizationMembersResponse["data"][number];

function isObjectRecord(value: unknown): value is Record<string, unknown> {
  return typeof value === "object" && value !== null;
}

function isStringArray(value: unknown): value is string[] {
  return Array.isArray(value) && value.every((item) => typeof item === "string");
}

function isStringOrNull(value: unknown): value is string | null {
  return value === null || typeof value === "string";
}

function isOrganization(value: unknown): value is OrganizationResponse["data"] {
  return (
    isObjectRecord(value) &&
    typeof value.id === "string" &&
    typeof value.name === "string" &&
    typeof value.createdAt === "string" &&
    typeof value.updatedAt === "string"
  );
}

function isOrganizationMember(value: unknown): value is OrganizationMemberRow {
  return (
    isObjectRecord(value) &&
    typeof value.userId === "string" &&
    typeof value.email === "string" &&
    typeof value.status === "string" &&
    isStringArray(value.roles) &&
    typeof value.joinedAt === "string"
  );
}

function isPageEnvelope(value: unknown): value is PageEnvelope {
  if (!isObjectRecord(value) || !isObjectRecord(value.links)) {
    return false;
  }
  return (
    typeof value.hasNext === "boolean" &&
    typeof value.hasPrev === "boolean" &&
    (value.count === null || typeof value.count === "number") &&
    isStringOrNull(value.links.next) &&
    isStringOrNull(value.links.prev)
  );
}

export function isOrganizationResponse(value: unknown): value is OrganizationResponse {
  return isObjectRecord(value) && isOrganization(value.data);
}

export function isOrganizationMembersResponse(
  value: unknown,
): value is OrganizationMembersResponse {
  return (
    isObjectRecord(value) &&
    Array.isArray(value.data) &&
    value.data.every(isOrganizationMember) &&
    isPageEnvelope(value.pagination)
  );
}

// The contract types `status` and `roles` as strings; the domain narrows them to the enums the PWA declares.
// The narrowing is a claim, not a check — a token this build does not know still arrives, and the badges
// render it as text.
function toMember(row: OrganizationMemberRow): OrganizationMember {
  return {
    userId: row.userId,
    email: row.email,
    status: row.status as UserStatus,
    roles: row.roles as Role[],
    joinedAt: row.joinedAt,
  };
}

function toMemberPage(response: OrganizationMembersResponse): OrganizationMemberPage {
  return {
    items: response.data.map(toMember),
    hasNext: response.pagination.hasNext,
    hasPrev: response.pagination.hasPrev,
    count: response.pagination.count,
    links: response.pagination.links,
  };
}

/**
 * Live adapter over the organization read routes. The first member page is a plain query (sort + limit, no
 * filter and no cursor); every later page is the server-composed link followed verbatim, so navigation has a
 * single authority. The list is asked oldest membership first — the join date is the one order the route
 * publishes.
 */
@injectable()
export class ApiOrganizationRepository implements OrganizationRepository {
  constructor(@inject("HttpClient") private readonly httpClient: HttpClient) {}

  async profile(): Promise<Organization> {
    const response = await this.httpClient.get(
      API_ENDPOINTS.ORGANIZATION.PROFILE,
      isOrganizationResponse,
    );
    return response.data;
  }

  async members(limit: number): Promise<OrganizationMemberPage> {
    const params = new URLSearchParams({
      sort: "joinedAt",
      direction: "ASC",
      limit: String(Math.min(limit, WIRE_MAX_LIMIT)),
    });
    const response = await this.httpClient.get(
      `${API_ENDPOINTS.ORGANIZATION.MEMBERS}?${params.toString()}`,
      isOrganizationMembersResponse,
    );
    return toMemberPage(response);
  }

  async followMembers(link: string): Promise<OrganizationMemberPage> {
    const response = await this.httpClient.get(
      sameOriginPaginationLink(link),
      isOrganizationMembersResponse,
    );
    return toMemberPage(response);
  }
}
