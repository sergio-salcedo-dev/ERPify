import { realpathSync } from "node:fs";
import { createRequire } from "node:module";

import { describe, expect, it } from "vitest";

import manifest from "../package.json";

// TypeScript is installed twice, in the layout its own release notes give for a tree whose tools still read the
// JavaScript API that 7 removed: `tsc` is 7, and `import "typescript"` is 6, under the npm aliases of package.json.
// Dependabot skips aliased packages, so nobody else says when the second one can go. This does, on the change that
// moves typescript-eslint.
const require = createRequire(import.meta.url);

type InstalledManifest = {
  name: string;
  version: string;
  peerDependencies?: Record<string, string>;
};

const installed = (path: string) => require(`${path}/package.json`) as InstalledManifest;

const admitted = () => installed("@typescript-eslint/parser").peerDependencies?.typescript ?? "";

// The copy typescript-eslint reads its own bounds with.
const semver = createRequire(require.resolve("@typescript-eslint/typescript-estree"))("semver") as {
  satisfies: (version: string, range: string) => boolean;
  intersects: (one: string, other: string) => boolean;
};

describe("the two TypeScript versions", () => {
  it("checks types with 7", () => {
    const native = installed("@typescript/native");

    expect(native.name).toBe("typescript");
    expect(native.version).toMatch(/^7\./);
    expect(
      realpathSync("node_modules/.bin/tsc"),
      "`tsc` is not 7: an incremental npm update links the copy it moved last. Run `npm ci`.",
    ).toContain("node_modules/@typescript/native/");
    expect(manifest.scripts.typecheck).toBe("tsc --noEmit");
  });

  it("gives 6 to the tools that read the compiler's API", () => {
    // The compiler and not its package: the alias is a wrapper with a version of its own.
    const compiler = (require("typescript") as { version: string }).version;

    expect(compiler).toMatch(/^6\./);
    expect(semver.satisfies(compiler, admitted()), `typescript-eslint admits ${admitted()}`).toBe(
      true,
    );
  });

  it("still needs 6, because typescript-eslint admits nothing later", () => {
    expect(
      semver.intersects(admitted(), ">=6.1.0"),
      `typescript-eslint now admits ${admitted()}. If that holds 7: set \`typescript\` to ^7 in package.json, remove ` +
        "`@typescript/native` and this file, and let Dependabot watch it again. If not, correct the bound here.",
    ).toBe(false);
  });
});
