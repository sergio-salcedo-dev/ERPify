import { globSync, readFileSync } from "node:fs";
import path from "node:path";
import { describe, expect, it } from "vitest";

/**
 * Who sends a request by themselves, and not through the client that says on each one which session the page was drawn
 * for. A write that skipped it would be refused to whoever works in several organizations.
 *
 * It reads text, so a request made through an alias of these names is not seen.
 */
const ROOT = path.resolve(__dirname, "..", "src");

const calling = (pattern: RegExp): string[] =>
  globSync("**/*.{ts,tsx}", { cwd: ROOT })
    .filter((file) => pattern.test(readFileSync(path.join(ROOT, file), "utf8")))
    .map((file) => file.split(path.sep).join("/"))
    .sort((a, b) => a.localeCompare(b));

describe("who calls the API", () => {
  it("reads the whole source", () => {
    expect(calling(/./).length).toBeGreaterThan(400);
  });

  it("leaves every request to the client, but the two of the development tools, which only read", () => {
    expect(calling(/(?<![.\w])fetch\(|new XMLHttpRequest/)).toEqual([
      "context/shared/dev-tools/infrastructure/frankenphpHotReload.ts",
      "context/shared/dev-tools/infrastructure/ui/SymfonyDebugToolbar.tsx",
      "context/shared/http-client/infrastructure/FetchHttpClient.ts",
    ]);
  });

  it("sends nothing the browser could add no header to", () => {
    expect(calling(/sendBeacon/)).toEqual([]);
  });
});
