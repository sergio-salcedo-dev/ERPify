import { Routes } from "@/context/shared/routing/domain/Routes";

/**
 * Organization **UI navigation** routes. The page shares its parent path with the `Employees` leaf beside it
 * in the menu, which is why it sits under `/companies`.
 */
export const organizationRoutes = {
  /** The signed-in user's organization: its profile and its members. */
  profile: `${Routes.BACKOFFICE}/companies`,
} as const;
