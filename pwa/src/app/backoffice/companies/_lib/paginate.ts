// Page-size options for the member list, all within the API's `limit` ceiling of 100.
export const MEMBERS_PAGE_SIZE_OPTIONS = [25, 50, 100] as const;
export type MembersPageSize = (typeof MEMBERS_PAGE_SIZE_OPTIONS)[number];
export const MEMBERS_PAGE_SIZE_DEFAULT: MembersPageSize = 25;

/** Membership guard: narrows an arbitrary page size to a supported option. */
export function isMembersPageSize(value: number): value is MembersPageSize {
  return (MEMBERS_PAGE_SIZE_OPTIONS as readonly number[]).includes(value);
}
