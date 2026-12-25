/**
 * Literals that are the datum itself, by the file showing them: a machine's name for a thing, which no language
 * translates. The gate over hardcoded copy checks that each is still shown, so none outlives its use.
 */
export const SHOWN_DATA: Readonly<Record<string, readonly string[]>> = {
  // The member names of the API's `debug` block, which only a development build receives.
  "src/components/erpify/ProblemDisplay.tsx": ["exception", "message", "file", "chain"],
  // Files of the repository a page names.
  "src/app/backoffice/about/page.tsx": ["docs/bounded-contexts.md"],
  "src/app/backoffice/roadmap/page.tsx": ["roadmap.ts"],
  // The product's name.
  "src/components/erpify/Logo.tsx": ["Erpify"],
  // The sentinel the API writes over an erased value.
  "src/context/backoffice/audit/infrastructure/ui/RedactedValue.tsx": ["[REDACTED]"],
};

/** What of these literals of a file is copy: the exemption is this text in this file, and nothing else. */
export function withoutData(file: string, texts: readonly string[]): string[] {
  const data = SHOWN_DATA[file] ?? [];
  return texts.filter((text) => !data.includes(text));
}
