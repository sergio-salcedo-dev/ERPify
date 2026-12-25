import { describe, expect, it } from "vitest";
import {
  activeEntryPath,
  activeItem,
  isItemPlanned,
  matchesPath,
} from "@/app/backoffice/_lib/menuState";
import type { NavItem } from "@/app/backoffice/_lib/backofficeMenu";
import { Routes } from "@/context/shared/routing/domain/Routes";
import { menuIn } from "../_menu";

const BANKS = `${Routes.BACKOFFICE}/banks`;
const BANK_ACCOUNTS = `${Routes.BACKOFFICE}/bank-accounts`;
const COMPANIES = `${Routes.BACKOFFICE}/companies`;
const EMPLOYEES = `${Routes.BACKOFFICE}/companies/employees`;

function itemNamed(name: string): NavItem {
  const item = menuIn()
    .groups.flatMap((group) => group.items)
    .find((i) => i.name === name);
  if (item === undefined) throw new Error(`The navigation model no longer declares "${name}".`);
  return item;
}

describe("matchesPath", () => {
  it("keeps a record's detail and edit pages under their list's entry", () => {
    expect(matchesPath(BANKS, BANKS)).toBe(true);
    expect(matchesPath(`${BANKS}/0190aaaa-bbbb-7ccc-8ddd-0e1f2a3b4c5d`, BANKS)).toBe(true);
    expect(matchesPath(`${BANKS}/0190aaaa-bbbb-7ccc-8ddd-0e1f2a3b4c5d/edit`, BANKS)).toBe(true);
  });

  it("matches on a segment boundary, so one entry never claims a sibling sharing its prefix", () => {
    expect(matchesPath(BANK_ACCOUNTS, BANKS)).toBe(false);
  });

  it("matches the back-office root exactly, since as a prefix it would match every route", () => {
    expect(matchesPath(Routes.BACKOFFICE, Routes.BACKOFFICE)).toBe(true);
    expect(matchesPath(BANKS, Routes.BACKOFFICE)).toBe(false);
  });
});

describe("activeEntryPath", () => {
  it("lights the most specific sibling when several match by prefix", () => {
    expect(activeEntryPath(EMPLOYEES, [COMPANIES, EMPLOYEES])).toBe(EMPLOYEES);
    expect(activeEntryPath(COMPANIES, [COMPANIES, EMPLOYEES])).toBe(COMPANIES);
  });

  it("lights nothing when no sibling matches", () => {
    expect(activeEntryPath(BANKS, [COMPANIES, EMPLOYEES])).toBeUndefined();
  });
});

describe("activeItem", () => {
  const items = menuIn().groups.flatMap((group) => group.items);
  const litOn = (pathname: string) => activeItem(pathname, items)?.name;

  it("keeps Treasury lit on a bank's detail page", () => {
    expect(litOn(`${BANKS}/0190aaaa-bbbb-7ccc-8ddd-0e1f2a3b4c5d`)).toBe("Treasury");
  });

  it("does not light the Dashboard from a nested route", () => {
    expect(litOn(BANKS)).not.toBe("Dashboard");
    expect(litOn(Routes.BACKOFFICE)).toBe("Dashboard");
  });

  it("lights an entry of its own rather than the one whose path it extends", () => {
    expect(litOn(`${Routes.BACKOFFICE}/docs`)).toBe("Technical Explorer");
    expect(litOn(`${Routes.BACKOFFICE}/docs/flow`)).toBe("How ERPify Works");
    expect(litOn(`${Routes.BACKOFFICE}/docs/dictionary`)).toBe("Data Dictionary");
  });

  it("lights nothing on a route no entry holds", () => {
    expect(litOn(`${Routes.BACKOFFICE}/nowhere`)).toBeUndefined();
  });

  it("has one entry to light for every path, since no two declare the same one", () => {
    const paths = items.flatMap((item) => item.subItems?.map((sub) => sub.path) ?? [item.path]);
    expect(paths).toHaveLength(new Set(paths).size);
  });
});

describe("isItemPlanned", () => {
  it("marks a parent planned only when every leaf behind it is", () => {
    expect(isItemPlanned(itemNamed("Sales"))).toBe(true);
    // Banks and Bank Accounts are live; Transactions and Cash Flow are not.
    expect(isItemPlanned(itemNamed("Treasury"))).toBe(false);
  });

  it("never marks a live module planned", () => {
    expect(isItemPlanned(itemNamed("Dashboard"))).toBe(false);
    expect(isItemPlanned(itemNamed("Configuration"))).toBe(false);
  });
});
