import { describe, expect, it } from "vitest";
import { checkOriginalFilename } from "@/context/shared/documents/domain/checkOriginalFilename";

describe("checkOriginalFilename", () => {
  it.each([
    "certificate.pdf",
    "Certificado de titularidad (copia).pdf",
    "título.pdf",
    "a/b\\c.pdf",
    "\u0915\u094D\u200Dष.pdf", // a zero-width joiner, which real scripts need
    "é".repeat(127) + "a", // 255 bytes exactly
  ])("admits %j", (name) => {
    expect(checkOriginalFilename(name)).toEqual({ ok: true });
  });

  it.each([
    ["empty", ""],
    ["blank", "   "],
    ["a lone surrogate, which cannot be percent-encoded", "a\uD800.pdf"],
    ["not in NFC", "te\u0301.pdf"],
    ["over 255 bytes", "é".repeat(128)],
    ["a control character", "a\u0007.pdf"],
    ["a newline", "a\nb.pdf"],
    ["a bidi override", "evil\u202Efdp.exe"],
    ["a zero-width space", "a\u200Bb.pdf"],
    ["a line separator", "a\u2028b.pdf"],
    ["a private-use character", "a\uE000.pdf"],
  ])("refuses %s", (_label, name) => {
    expect(checkOriginalFilename(name)).toMatchObject({ ok: false });
  });
});
