import type { Role } from "@/context/shared/access/domain/Role";
import type { UserStatus } from "@/context/shared/access/domain/UserStatus";

/**
 * One member of the organization: the identity a membership binds, with the display data the member list
 * publishes. `userId` is the id the users register addresses the same person by, so it is what a row links
 * with; `joinedAt` is when the membership was granted.
 */
export interface OrganizationMember {
  userId: string;
  email: string;
  status: UserStatus;
  roles: Role[];
  joinedAt: string;
}
