import { Routes } from "@/context/shared/routing/domain/Routes";

/**
 * Organization **UI navigation** routes. The page lives at the path the navigation has always named for the
 * organization, so bookmarks and the menu keep pointing at one place.
 */
export const organizationRoutes = {
  /** The signed-in user's organization: its profile and its members. */
  profile: `${Routes.BACKOFFICE}/companies`,
} as const;
