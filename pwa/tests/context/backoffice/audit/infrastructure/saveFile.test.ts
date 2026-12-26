import { afterEach, describe, expect, it, vi } from "vitest";
import { saveFile } from "@/context/backoffice/audit/infrastructure/saveFile";

describe("saveFile", () => {
  afterEach(() => {
    vi.useRealTimers();
    vi.restoreAllMocks();
    vi.unstubAllGlobals();
  });

  it("downloads the content under its name, then lets go of it", () => {
    vi.useFakeTimers();
    const createObjectURL = vi.fn(() => "blob:https://localhost/1");
    const revokeObjectURL = vi.fn();
    vi.stubGlobal("URL", Object.assign(URL, { createObjectURL, revokeObjectURL }));
    const clicked: Array<{ href: string; download: string; attached: boolean }> = [];
    vi.spyOn(HTMLAnchorElement.prototype, "click").mockImplementation(function (
      this: HTMLAnchorElement,
    ) {
      clicked.push({ href: this.href, download: this.download, attached: this.isConnected });
    });
    const content = new Blob(["id"]);

    saveFile({ name: "audit-trail-2026-12-25.csv", content });

    expect(createObjectURL).toHaveBeenCalledExactlyOnceWith(content);
    expect(clicked).toEqual([
      { href: "blob:https://localhost/1", download: "audit-trail-2026-12-25.csv", attached: true },
    ]);
    expect(document.querySelector("a[download]")).toBeNull();
    expect(revokeObjectURL).not.toHaveBeenCalled();

    vi.runAllTimers();
    expect(revokeObjectURL).toHaveBeenCalledExactlyOnceWith("blob:https://localhost/1");
  });
});
