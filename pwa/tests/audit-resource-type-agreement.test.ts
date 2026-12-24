import { readFileSync } from "node:fs";
import path from "node:path";
import { describe, expect, it } from "vitest";
import { AuditResourceType } from "@/context/backoffice/audit/domain/AuditedRecord";

/**
 * A record's history is asked for by an equality on the resource type, and the two sides spell that
 * type independently: the entity in `auditResource()`, the PWA in `AuditResourceType`. A rename on
 * either side leaves every gate green and every history empty, so the PWA's spelling is read back
 * out of the entity that files the rows.
 *
 * A green proves the literal each entity hands `AuditResource::of()` is the one the PWA filters on.
 * It reads the source as text, so a type built from a constant or a variable would not be found —
 * which fails closed, as a missing literal.
 */
const API_SRC = path.resolve(__dirname, "..", "..", "api", "src");

const ENTITY_OF: Readonly<Record<AuditResourceType, string>> = {
  [AuditResourceType.Bank]: "Backoffice/Bank/Domain/Entity/Bank.php",
  [AuditResourceType.BankAccount]: "Backoffice/BankAccount/Domain/Entity/BankAccount.php",
};

describe("the resource types the PWA asks a history for", () => {
  it.each(Object.entries(ENTITY_OF))("%s is what its entity files its rows under", (type, file) => {
    const source = readFileSync(path.join(API_SRC, file), "utf8");
    const filed = [...source.matchAll(/AuditResource::of\(\s*'([^']+)'/g)].map((match) => match[1]);

    expect(filed).toEqual([type]);
  });
});
