import { Routes } from "@/context/shared/routing/domain/Routes";
import type { SectionTitles } from "@/app/backoffice/_lib/backofficeMenu";

/**
 * The title of the section `pathname` belongs to: the longest rule that matches, so a nested route
 * (e.g. `/profile/settings`, `/companies/employees`) resolves before its parent prefix. The rules
 * are derived from the navigation model, so titles and menu can never drift.
 */
export function sectionTitleFor(pathname: string, titles: SectionTitles): string {
  if (pathname === Routes.BACKOFFICE) return titles.root;
  let longest: readonly [string, string] | undefined;
  for (const rule of titles.rules) {
    const [prefix] = rule;
    const matches = pathname === prefix || pathname.startsWith(`${prefix}/`);
    if (matches && (longest === undefined || prefix.length > longest[0].length)) longest = rule;
  }
  return longest?.[1] ?? titles.fallback;
}
