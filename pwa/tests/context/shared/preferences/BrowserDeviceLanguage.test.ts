import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { BrowserDeviceLanguage } from "@/context/shared/preferences/infrastructure/BrowserDeviceLanguage";
import { BrowserUnclaimedChoice } from "@/context/shared/preferences/infrastructure/BrowserUnclaimedChoice";
import { installCookieJar, removeCookieJar } from "../../../_cookieJar";

beforeEach(() => localStorage.clear());
afterEach(() => {
  vi.restoreAllMocks();
  removeCookieJar();
  localStorage.clear();
});

describe("the language a browser holds", () => {
  it.each([
    ["erpify-locale=es", "es"],
    ["erpify-locale=fr", null],
    ["", null],
  ])("is what its cookie names, when it names one (%s)", (held, expected) => {
    installCookieJar({ held });
    expect(new BrowserDeviceLanguage().chosen()).toBe(expected);
  });

  it("stays unclaimed across page loads until an account takes it", () => {
    new BrowserDeviceLanguage().markUnclaimed();
    expect(new BrowserDeviceLanguage().isUnclaimed()).toBe(true);

    new BrowserDeviceLanguage().claim();
    expect(new BrowserDeviceLanguage().isUnclaimed()).toBe(false);
  });

  it("is not claimed by an account that took the theme", () => {
    new BrowserDeviceLanguage().markUnclaimed();
    new BrowserUnclaimedChoice("theme").claim();
    expect(new BrowserDeviceLanguage().isUnclaimed()).toBe(true);
  });

  it("is offered only from the page it was picked on when the browser refuses storage", () => {
    const refuse = () => {
      throw new DOMException("denied", "SecurityError");
    };
    vi.spyOn(Storage.prototype, "getItem").mockImplementation(refuse);
    vi.spyOn(Storage.prototype, "setItem").mockImplementation(refuse);
    vi.spyOn(Storage.prototype, "removeItem").mockImplementation(refuse);
    const device = new BrowserDeviceLanguage();

    expect(device.isUnclaimed()).toBe(false);
    device.markUnclaimed();
    expect(device.isUnclaimed()).toBe(true);
    expect(new BrowserDeviceLanguage().isUnclaimed()).toBe(false);
    device.claim();
    expect(device.isUnclaimed()).toBe(false);
  });
});
