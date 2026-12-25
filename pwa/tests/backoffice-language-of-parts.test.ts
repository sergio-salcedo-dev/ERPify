import { existsSync, readFileSync, readdirSync, statSync } from "node:fs";
import path from "node:path";
import { describe, expect, it } from "vitest";
import { renderedLiterals } from "./_renderedLiterals";

/**
 * The back-office shell speaks the reader's language, so a page inside it that still writes English in
 * its source has to say so (WCAG 3.1.2, language of parts); otherwise a screen reader pronounces it as
 * Spanish. A page is English when its own file or its private files render a literal the hardcoded-copy
 * gate counts, and it is declared when the page, or a layout between it and the shell, carries
 * `lang="en"`.
 *
 * A green does not see copy a page takes from outside its own folder, copy a portal renders outside the
 * declared element, a declaration left behind on a page that has been translated, nor a literal the hardcoded-copy gate is itself blind to.
 */
const BACKOFFICE = path.resolve(__dirname, "../src/app/backoffice");
const ENGLISH_RE = /\blang="en"/;

function pagesUnder(directory: string): string[] {
  return readdirSync(directory).flatMap((entry) => {
    const full = path.join(directory, entry);
    if (statSync(full).isDirectory()) return entry.startsWith("_") ? [] : pagesUnder(full);
    return entry === "page.tsx" ? [full] : [];
  });
}

/** The page and every file of the private folders beside it. */
function ownFiles(page: string): string[] {
  const beside = path.dirname(page);
  const privates = readdirSync(beside).filter((entry) => entry.startsWith("_"));
  // The root page's private folders are the shell's, which every page shares.
  const folders = beside === BACKOFFICE ? [] : privates;
  const within = (directory: string): string[] =>
    readdirSync(directory).flatMap((entry) => {
      const full = path.join(directory, entry);
      if (statSync(full).isDirectory()) return within(full);
      return entry.endsWith(".tsx") ? [full] : [];
    });
  return [page, ...folders.flatMap((folder) => within(path.join(beside, folder)))];
}

function writesEnglish(page: string): boolean {
  return ownFiles(page).some(
    (file) => renderedLiterals(file, readFileSync(file, "utf8")).length > 0,
  );
}

function declaresEnglish(page: string): boolean {
  if (ENGLISH_RE.test(readFileSync(page, "utf8"))) return true;
  for (let dir = path.dirname(page); dir !== BACKOFFICE; dir = path.dirname(dir)) {
    const layout = path.join(dir, "layout.tsx");
    if (existsSync(layout) && ENGLISH_RE.test(readFileSync(layout, "utf8"))) return true;
  }
  return false;
}

const PAGES = pagesUnder(BACKOFFICE).sort();
const named = (pages: string[]): string[] => pages.map((page) => path.relative(BACKOFFICE, page));

describe("a back-office page declares the language it is written in", () => {
  it("reads both kinds of page, so neither claim below holds over nothing", () => {
    expect(PAGES.filter(writesEnglish).length).toBeGreaterThan(5);
    expect(PAGES.filter((page) => !writesEnglish(page)).length).toBeGreaterThan(30);
  });

  it("marks every page that writes English as English", () => {
    const silent = PAGES.filter((page) => writesEnglish(page) && !declaresEnglish(page));
    expect(named(silent)).toEqual([]);
  });

  it("does not mark the shell, whose words follow the reader", () => {
    expect(readFileSync(path.join(BACKOFFICE, "layout.tsx"), "utf8")).not.toMatch(ENGLISH_RE);
  });
});
