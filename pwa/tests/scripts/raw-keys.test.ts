import { describe, expect, it } from "vitest";
import { rawKeysIn } from "../e2e/helpers/raw-keys";

describe("rawKeysIn", () => {
  it("finds the key a message with no translation prints", () => {
    expect(rawKeysIn("banks.form.created")).toEqual(["banks.form.created"]);
    expect(rawKeysIn("Bancos (routes.banks) y\nauth.login.title.")).toEqual([
      "routes.banks",
      "auth.login.title",
    ]);
  });

  it("does not take words, addresses, files or paths for one", () => {
    expect(rawKeysIn("Los bancos. banks. Nuevo banco")).toEqual([]);
    expect(rawKeysIn("users.ada@erpify.test")).toEqual([]);
    expect(rawKeysIn("ada@banks.test, docs/roadmap.ts, https://auth.example.test/a")).toEqual([]);
  });
});
