import { readFileSync } from "node:fs";
import path from "node:path";
import { describe, expect, it } from "vitest";
import { ActorType } from "@/context/backoffice/audit/domain/AuditEntry";
import { useAuditLabels } from "@/context/backoffice/audit/infrastructure/ui/useAuditLabels";
import { Locale } from "@/context/shared/i18n/domain/Locale";
import { renderHookWithIntl } from "../../../../../_intl";

const labelsIn = (locale: Locale) =>
  renderHookWithIntl(() => useAuditLabels(), locale).result.current;

describe("useAuditLabels", () => {
  it.each([
    ["BANK_ACCOUNTS_VIEWED", "Bank accounts viewed", "Cuentas bancarias consultadas"],
    ["ACCESS_DENIED", "Access denied", "Acceso denegado"],
    ["AUDIT_TRAIL_EXPORTED", "Audit Trail Exported", "Registro de auditoría exportado"],
    ["GDPR_ERASURE_EXECUTED", "GDPR erasure executed", "Supresión RGPD ejecutada"],
    ["BANK_ACCOUNT_CREATED", "Bank account created", "Cuenta bancaria creada"],
    ["BANK_ACCOUNT_UPDATED", "Bank account updated", "Cuenta bancaria modificada"],
    ["BANK_ACCOUNT_DELETED", "Bank account deleted", "Cuenta bancaria eliminada"],
  ])("names the action %s in the language of the surface", (token, english, spanish) => {
    expect(labelsIn(Locale.EN).action(token)).toEqual({ text: english });
    expect(labelsIn(Locale.ES).action(token)).toEqual({ text: spanish });
  });

  /**
   * The API's own registry of the actions it writes (`api/.audit-evidence-actions`, kept complete by
   * `php.lint.audit-evidence`). It does not hold the change-capture actions, whose names are derived, nor the
   * open-ended `ROUTE_*` family, which is spelled out in English on purpose.
   */
  it("names every action the API declares, so none falls back to English on a Spanish page", () => {
    const registry = readFileSync(
      path.resolve(__dirname, "../../../../../../../api/.audit-evidence-actions"),
      "utf8",
    );
    const declared = [...registry.matchAll(/^([A-Z][A-Z0-9_]+)\s*=>/gm)].map(([, token]) => token);
    const labels = labelsIn(Locale.ES);

    expect(declared.length).toBeGreaterThan(30);
    expect(declared.filter((token) => labels.action(token).lang !== undefined)).toEqual([]);
  });

  it.each([
    ["name", "Name", "Nombre"],
    ["shortName", "Code", "Código"],
    ["holderName", "Holder", "Titular"],
    ["iban", "IBAN", "IBAN"],
    ["bic", "BIC", "BIC"],
  ])("names the field %s in the language of the surface", (key, english, spanish) => {
    expect(labelsIn(Locale.EN).field(key)).toEqual({ text: english });
    expect(labelsIn(Locale.ES).field(key)).toEqual({ text: spanish });
  });

  it("spells out a token nobody named, and declares those words English", () => {
    const labels = labelsIn(Locale.ES);

    expect(labels.action("ROUTE_BACKOFFICE_BANK_SEARCH")).toEqual({
      text: "Backoffice Bank Search",
      lang: Locale.EN,
    });
    expect(labels.field("legalName")).toEqual({ text: "Legal Name", lang: Locale.EN });
    expect(labels.actorType("robot")).toEqual({ text: "robot", lang: Locale.EN });
  });

  it("treats an inherited property name as an unnamed token", () => {
    expect(labelsIn(Locale.ES).action("constructor").lang).toBe(Locale.EN);
  });

  it("names who acted", () => {
    expect(labelsIn(Locale.ES).actorType(ActorType.System)).toEqual({ text: "sistema" });
  });
});
