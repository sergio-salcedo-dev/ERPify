import { afterEach, beforeEach, describe, expect, it } from "vitest";
import { rawKeysIn, shownText } from "../e2e/helpers/raw-keys";

describe("shownText", () => {
  // jsdom draws nothing, so what is visible is read here from the `hidden` attribute alone.
  beforeEach(() => {
    Element.prototype.checkVisibility = function (this: Element) {
      return this.closest("[hidden]") === null;
    };
  });
  afterEach(() => {
    Reflect.deleteProperty(Element.prototype, "checkVisibility");
    document.body.innerHTML = "";
    document.title = "";
  });

  it("reads a text as the document holds it, whatever a style makes of it", () => {
    document.body.innerHTML = `
      <p style="text-transform: uppercase">shell.menu.sales</p>
      <p style="text-transform: capitalize">banks.form.created</p>`;

    expect(rawKeysIn(shownText())).toEqual(["shell.menu.sales", "banks.form.created"]);
  });

  it("reads the title, the options of a list and what only assistive technology is told", () => {
    document.title = "routes.banks";
    document.body.innerHTML = `
      <select><option>banks.a</option></select>
      <button aria-label="banks.b" title="banks.c"></button>
      <input placeholder="banks.d"><img alt="banks.e"><p aria-description="banks.f"></p>`;

    expect(rawKeysIn(shownText()).sort()).toEqual([
      "banks.a",
      "banks.b",
      "banks.c",
      "banks.d",
      "banks.e",
      "banks.f",
      "routes.banks",
    ]);
  });

  it("leaves out what is no text of the page, or is hidden", () => {
    document.body.innerHTML = `
      <script>banks.a</script><style>banks.b</style><noscript>banks.c</noscript>
      <div hidden><p>banks.d</p></div>`;

    expect(rawKeysIn(shownText())).toEqual([]);
  });
});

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
