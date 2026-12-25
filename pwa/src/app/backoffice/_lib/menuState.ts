import { Routes } from "@/context/shared/routing/domain/Routes";
import { isPlannedPath } from "./plannedModules";
import type { NavItem } from "./backofficeMenu";

/**
 * Whether the current route is `path` or lives under it, so a record's detail or edit page keeps
 * its list's entry lit. The back-office root is the one exact match: as a prefix of every route it
 * would light the Dashboard everywhere. The `/` boundary keeps `/banks` from claiming
 * `/bank-accounts`.
 */
export function matchesPath(pathname: string, path: string): boolean {
  if (path === Routes.BACKOFFICE || path === Routes.HOME) return pathname === path;
  return pathname === path || pathname.startsWith(`${path}/`);
}

/**
 * The one entry among `paths` the current route belongs to: the longest that matches, so on
 * `/companies/employees` the Employees leaf is lit and its sibling at `/companies` — which also matches
 * by prefix — is not. `undefined` when none matches.
 */
export function activeEntryPath(pathname: string, paths: readonly string[]): string | undefined {
  return paths
    .filter((path) => matchesPath(pathname, path))
    .reduce<string | undefined>(
      (longest, path) => (longest === undefined || path.length > longest.length ? path : longest),
      undefined,
    );
}

/** The routes an entry stands for: its leaves when it has some, else its own. */
function pathsOf(item: NavItem): readonly string[] {
  return item.subItems && item.subItems.length > 0
    ? item.subItems.map((sub) => sub.path)
    : [item.path];
}

/**
 * The one top-level entry that holds the current route. Every entry on screen is compared at once,
 * because one entry's path can extend another's: `/docs/flow` is an entry of its own beside `/docs`.
 */
export function activeItem(pathname: string, items: readonly NavItem[]): NavItem | undefined {
  const active = activeEntryPath(pathname, items.flatMap(pathsOf));
  return active === undefined ? undefined : items.find((item) => pathsOf(item).includes(active));
}

/**
 * Whether an entry leads only to modules that are not built yet. A parent is planned when every
 * leaf it opens is — Treasury, with live Banks beside planned Cash Flow, is not.
 */
export function isItemPlanned(item: NavItem): boolean {
  if (item.subItems && item.subItems.length > 0) {
    return item.subItems.every((sub) => isPlannedPath(sub.path));
  }
  return isPlannedPath(item.path);
}
