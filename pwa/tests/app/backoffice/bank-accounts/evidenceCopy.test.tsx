import { describe, expect, it } from "vitest";
import { renderHookWithIntl } from "../../../_intl";
import {
  useEvidenceCopy,
  type EvidenceCopy,
} from "@/app/backoffice/bank-accounts/[id]/_lib/useEvidenceCopy";
import { useDeleteRefusal } from "@/app/backoffice/bank-accounts/[id]/_lib/useDeleteRefusal";
import type { ProblemDetails } from "@/context/shared/error/domain/ProblemDetails";
import { Locale } from "@/context/shared/i18n/domain/Locale";

function problem(
  type: string,
  status: number,
  extra: Record<string, unknown> = {},
): ProblemDetails {
  return { type, title: "server title", status, instance: "i", "correlation-id": "c", ...extra };
}

function copyIn(locale: Locale): EvidenceCopy {
  return renderHookWithIntl(() => useEvidenceCopy(), locale).result.current;
}

const en = copyIn(Locale.EN);
const es = copyIn(Locale.ES);

describe("why a filing step failed", () => {
  it.each([
    [
      "bank-account-not-found",
      404,
      "attach",
      "This account no longer exists. Reload the page.",
      "Esta cuenta ya no existe. Recarga la página.",
    ],
    [
      "bank-account-evidence-already-attached",
      409,
      "attach",
      "This document is already attached to the account.",
      "Este documento ya está adjunto a la cuenta.",
    ],
    [
      "about:blank",
      408,
      "upload",
      "The upload was interrupted, so nothing was kept. Try again.",
      "La subida se ha interrumpido, así que no se ha guardado nada. Inténtalo de nuevo.",
    ],
    [
      "about:blank",
      500,
      "upload",
      "The file could not be uploaded.",
      "No se ha podido subir el archivo.",
    ],
    [
      "about:blank",
      500,
      "attach",
      "The document could not be attached.",
      "No se ha podido adjuntar el documento.",
    ],
  ] as const)("says %s (%i) at the %s", (type, status, stage, english, spanish) => {
    expect(en.attachFailed(problem(type, status), stage)).toBe(english);
    expect(es.attachFailed(problem(type, status), stage)).toBe(spanish);
  });

  it.each([
    ["bank-account-evidence-unavailable", 422, "attach", /scan flagged it/],
    ["bank-account-evidence-retention-mismatch", 422, "attach", /different retention terms/],
    ["bank-account-evidence-attached-elsewhere", 409, "attach", /evidence of another bank account/],
    ["gone", 410, "attach", /read-only/],
    ["gone", 410, "upload", /expired/],
    ["length-required", 411, "upload", /size of the upload could not be confirmed/],
    ["content-length-mismatch", 422, "upload", /changed size/],
    ["invalid-filename", 422, "upload", /Rename the file/],
    ["aborted-upload", 422, "upload", /interrupted/],
    ["upload-in-progress", 409, "upload", /already being uploaded/],
    ["idempotency-key-conflict", 409, "upload", /clashes with an earlier one/],
    ["network-error", 0, "upload", /connection to the server was lost/],
    ["request-timeout", 0, "upload", /did not answer in time/],
    ["validation-failed", 422, "upload", /at most 100 MB/],
    ["unauthorized", 401, "attach", /Sign in again/],
    ["forbidden", 403, "attach", /do not have permission to attach evidence/],
  ] as const)("words %s (%i) at the %s for its own reason", (type, status, stage, english) => {
    expect(en.attachFailed(problem(type, status), stage)).toMatch(english);
  });

  it("never advises checking the list after an upload, which shows attached evidence only", () => {
    expect(en.attachFailed(problem("request-timeout", 0), "upload")).not.toMatch(/list/i);
    expect(es.attachFailed(problem("request-timeout", 0), "upload")).not.toMatch(/lista/i);
  });

  it("waits as long as the throttle says, one second included", () => {
    const throttled = (retryAfterSeconds?: number) =>
      problem("rate-limited", 429, { retryAfterSeconds });
    expect(en.attachFailed(throttled(5), "upload")).toBe(
      "Too many uploads in a short time. Wait 5 seconds and try again.",
    );
    expect(en.attachFailed(throttled(1), "upload")).toMatch(/Wait 1 second and/);
    expect(es.attachFailed(throttled(1), "upload")).toMatch(/Espera 1 segundo e/);
    expect(en.attachFailed(throttled(), "upload")).toBe(
      "Too many uploads at once. Wait a moment and try again.",
    );
  });
});

describe("what became of the file", () => {
  const upload = { stage: "upload", fileName: "acta.pdf" } as const;
  const attach = { stage: "attach", contentSent: true, fileName: "acta.pdf" } as const;

  it.each([
    [
      "an upload that may have been filed",
      { ...upload, contentSent: true, problem: problem("network-error", 0) },
      /not known whether "acta\.pdf" was filed/,
      /No se sabe si «acta\.pdf» se ha archivado/,
    ],
    [
      "an upload that filed nothing",
      { ...upload, contentSent: false, problem: problem("network-error", 0) },
      /"acta\.pdf" was not kept/,
      /«acta\.pdf» no se ha guardado/,
    ],
    [
      "an attach nobody can vouch for",
      { ...attach, problem: problem("about:blank", 500) },
      /not known whether it was attached/,
      /no se sabe si se ha adjuntado/,
    ],
    [
      "an attach worth repeating",
      { ...attach, problem: problem("rate-limited", 429) },
      /will not upload it twice/,
      /no se subirá dos veces/,
    ],
    [
      "an attach refused for good",
      { ...attach, problem: problem("forbidden", 403) },
      /administrator can find it in the documents listing/,
      /administrador puede encontrarlo en la lista de documentos/,
    ],
  ] as const)("tells %s", (_case, failure, english, spanish) => {
    expect(en.afterFailure(failure)).toMatch(english);
    expect(es.afterFailure(failure)).toMatch(spanish);
  });
});

describe("why an erasure failed", () => {
  it.each([
    ["document-not-found", 404, "This document no longer exists. The list has been reloaded."],
    [
      "erasure-ledger-unavailable",
      503,
      "The erasure could not be recorded, so nothing was erased. Try again.",
    ],
    ["unauthorized", 401, "Your session has expired. Sign in again to continue."],
    ["forbidden", 403, "You do not have permission to erase documents."],
    [
      "rate-limited",
      429,
      "Too many password attempts. The limit is shared with every other check of your password. Wait a few minutes before trying again.",
    ],
    ["validation-failed", 422, "The document could not be erased."],
  ] as const)("says %s (%i)", (type, status, english) => {
    expect(en.eraseFailed(problem(type, status))).toBe(english);
  });

  it.each([
    ["erasure-outcome-unknown", 503],
    ["network-error", 0],
  ] as const)("does not claim %s failed, and asks to check first", (type, status) => {
    expect(en.eraseFailed(problem(type, status))).toMatch(
      /not known whether the document was erased.*check the document before trying again/,
    );
    expect(es.eraseFailed(problem(type, status))).toMatch(
      /No se sabe si el documento se ha borrado.*comprueba el documento/,
    );
  });

  it("waits as long as the server says when the proof budget is spent", () => {
    const spent = (retryAfterSeconds: number) =>
      problem("rate-limited", 429, { retryAfterSeconds });
    expect(en.eraseFailed(spent(90))).toMatch(
      /every other check of your password\. Wait 90 seconds before trying again\.$/,
    );
    expect(en.eraseFailed(spent(1))).toMatch(/Wait 1 second before/);
    expect(es.eraseFailed(spent(90))).toMatch(/Espera 90 segundos antes/);
  });
});

describe("why a chosen file was refused", () => {
  it.each([
    ["empty", /file is empty/, /archivo está vacío/],
    ["too-large", /larger than 100 MB/, /supera los 100 MB/],
    ["invalid-name", /longer than 255 bytes/, /supera los 255 bytes/],
  ] as const)("words %s", (reason, english, spanish) => {
    expect(en.refused(reason)).toMatch(english);
    expect(es.refused(reason)).toMatch(spanish);
  });
});

describe("a refused account deletion", () => {
  const refusal = (sent: ProblemDetails, locale: Locale) =>
    renderHookWithIntl(() => useDeleteRefusal(sent), locale).result.current;

  it("counts the live evidence in the reader's language and declares it so", () => {
    const held = (liveDocuments?: number) =>
      problem("bank-account-has-live-evidence", 409, { liveDocuments });

    expect(refusal(held(1), Locale.EN)?.problem.title).toMatch(/1 evidence document that is not/);
    expect(refusal(held(2), Locale.EN)?.problem.title).toMatch(/2 evidence documents that are not/);
    expect(refusal(held(), Locale.EN)?.problem.title).toMatch(/holds evidence documents that are/);
    expect(refusal(held(1), Locale.ES)?.problem.title).toMatch(/1 documento justificativo/);
    expect(refusal(held(2), Locale.ES)).toMatchObject({
      writtenIn: "es",
      problem: { title: expect.stringMatching(/2 documentos justificativos/) },
    });
  });

  it("leaves any other refusal in the server's words, undeclared", () => {
    const other = problem("bank-account-not-closed", 409);
    expect(refusal(other, Locale.ES)).toEqual({ problem: other });
  });
});
