import type { PageEnvelope } from "@/context/shared/search/domain";
import type { Organization } from "./Organization";
import type { OrganizationMember } from "./OrganizationMember";

/** One keyset page of members plus the cursor-only envelope. */
export type OrganizationMemberPage = { items: OrganizationMember[] } & PageEnvelope;

/**
 * Read port over the caller's organization. No method takes an organization id: which organization is read
 * is decided by the server from the session, so there is none a caller could supply.
 */
export interface OrganizationRepository {
  profile(): Promise<Organization>;
  /** First page of the member list, ordered by email. */
  members(limit: number): Promise<OrganizationMemberPage>;
  /** Follows a server-issued pagination link verbatim. */
  followMembers(link: string): Promise<OrganizationMemberPage>;
}

export const ORGANIZATION_REPOSITORY_KEY = "BackOfficeOrganizationRepository";
