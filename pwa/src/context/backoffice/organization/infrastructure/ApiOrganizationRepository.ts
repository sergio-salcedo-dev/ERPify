import { inject, injectable } from "inversify";
import { API_ENDPOINTS } from "@/context/shared/http-client/infrastructure/ApiEndpoints";
import type { HttpClient } from "@/context/shared/http-client/domain/HttpClient";
import { WIRE_MAX_LIMIT, type PageEnvelope } from "@/context/shared/search/domain";
import { sameOriginPaginationLink } from "@/context/shared/search/infrastructure/sameOriginPaginationLink";
import type { Organization } from "../domain/Organization";
import type { OrganizationMember } from "../domain/OrganizationMember";
import type {
  OrganizationMemberPage,
  OrganizationRepository,
} from "../domain/OrganizationRepository";

interface OrganizationResponse {
  data: Organization;
}

interface OrganizationMembersResponse {
  data: OrganizationMember[];
  pagination: PageEnvelope;
}

function isObjectRecord(value: unknown): value is Record<string, unknown> {
  return typeof value === "object" && value !== null;
}

function isStringArray(value: unknown): value is string[] {
  return Array.isArray(value) && value.every((item) => typeof item === "string");
}

function isStringOrNull(value: unknown): value is string | null {
  return value === null || typeof value === "string";
}

function isOrganization(value: unknown): value is Organization {
  return (
    isObjectRecord(value) &&
    typeof value.id === "string" &&
    typeof value.name === "string" &&
    typeof value.createdAt === "string" &&
    typeof value.updatedAt === "string"
  );
}

// The guard proves the shape, not enum membership: the API sends the enum values the PWA declares, so
// `status` / `roles` are trusted as strings once they are strings.
function isOrganizationMember(value: unknown): value is OrganizationMember {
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

function toMemberPage(response: OrganizationMembersResponse): OrganizationMemberPage {
  return {
    items: response.data,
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
