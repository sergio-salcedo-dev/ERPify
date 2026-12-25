import { existsSync, readFileSync } from "node:fs";
import { resolve } from "node:path";
import { beforeEach, describe, expect, it, vi } from "vitest";
import { screen, within } from "@testing-library/react";
import { PlannedModules, isPlannedPath } from "@/app/backoffice/_lib/plannedModules";
import { PlannedModulePage } from "@/app/backoffice/_components/PlannedModulePage";
import { roadmapModule, roadmapModuleAnchor } from "@/app/backoffice/roadmap/_lib/roadmap";
import { Routes } from "@/context/shared/routing/domain/Routes";
import { Locale } from "@/context/shared/i18n/domain/Locale";
import { renderServerWithIntl } from "../../../_intl";
import { speak } from "../../../_intlServer";
import { misdeclaredWords } from "../../../_spokenLanguage";
import { menuIn } from "../_menu";

vi.mock("next-intl/server", () => import("../../../_intlServer"));

const APP_ROOT = resolve(__dirname, "../../../../src/app");

const MODULES = Object.entries(PlannedModules);

/** Parents that group nested routes but are not menu entries, reachable by URL truncation. */
const SECTION_LANDINGS: ReadonlySet<string> = new Set([
  `${Routes.BACKOFFICE}/catalog`,
  `${Routes.BACKOFFICE}/finance`,
  `${Routes.BACKOFFICE}/settings`,
]);

const { groups, account } = menuIn();
const MENU_PATHS: ReadonlySet<string> = new Set(
  [...groups.flatMap((group) => group.items), account].flatMap((item) => [
    item.path,
    ...(item.subItems ?? []).map((sub) => sub.path),
  ]),
);

function pageFileFor(path: string): string {
  return resolve(APP_ROOT, `.${path}`, "page.tsx");
}

describe("the planned-module registry", () => {
  it.each(MODULES)("%s points at a menu entry or a section landing", (_key, module) => {
    // A typo here would silently leave the real entry unmarked in the sidebar.
    expect(MENU_PATHS.has(module.path) || SECTION_LANDINGS.has(module.path)).toBe(true);
  });

  it.each(MODULES)("%s is the route that renders the planned page", (key, module) => {
    // Both directions: the route exists, and it is the one rendering THIS registry entry. A shipped
    // module whose line was not deleted would otherwise keep its "Soon" marker over a live page.
    const file = pageFileFor(module.path);
    expect(existsSync(file)).toBe(true);
    const source = readFileSync(file, "utf8");
    expect(source).toMatch(new RegExp(`<PlannedModulePage\\s+module={PlannedModules\\.${key}}`));

    // One message names the document and heads the page, so the two cannot drift apart.
    const title = /title: t\("([^"]+)"\)/.exec(source)?.[1];
    expect(title).toBeDefined();
    expect(source).toContain(`heading={t("${title}")}`);
  });

  it.each(MODULES.filter(([, module]) => "roadmapCode" in module))(
    "%s names a roadmap module that exists",
    (_key, module) => {
      expect(roadmapModule((module as { roadmapCode: string }).roadmapCode)).toBeDefined();
    },
  );

  it("answers exactly, so a live child under a planned parent stays live", () => {
    expect(isPlannedPath(`${Routes.BACKOFFICE}/finance`)).toBe(true);
    expect(isPlannedPath(`${Routes.BACKOFFICE}/finance/unknown`)).toBe(false);
    expect(isPlannedPath(`${Routes.BACKOFFICE}/banks`)).toBe(false);
  });
});

describe("PlannedModulePage", () => {
  beforeEach(() => speak(Locale.EN));

  it("says the module is not available, what it will cover, and links to its roadmap card", async () => {
    await renderServerWithIntl(
      <PlannedModulePage module={PlannedModules.INVOICES} heading="Invoicing" />,
    );

    expect(screen.getByRole("heading", { level: 1, name: "Invoicing" })).toBeInTheDocument();
    expect(screen.getByTestId("planned-module__status")).toHaveTextContent("Not available yet");

    const needs = screen.getByRole("region", { name: "What it will cover" });
    expect(
      within(needs)
        .getAllByRole("listitem")
        .map((item) => item.textContent),
    ).toEqual([
      "Issue and control client and supplier invoices.",
      "Track outstanding receipts and payments.",
      "See cashflow and treasury at a glance.",
      "Know the real cost and margin of every project.",
    ]);
    expect(needs).toHaveTextContent("Finance Layer (ERP Financial Core)");

    expect(screen.getByTestId("planned-module__roadmap-link")).toHaveAttribute(
      "href",
      `${Routes.BACKOFFICE}/roadmap#${roadmapModuleAnchor("2.3")}`,
    );
    expect(screen.getByTestId("planned-module__dashboard-link")).toHaveAttribute(
      "href",
      Routes.BACKOFFICE,
    );
  });

  it("states what the module is for when it is given a summary", async () => {
    await renderServerWithIntl(
      <PlannedModulePage
        module={PlannedModules.CLIENTS}
        heading="Clients"
        summary="Every customer, in one place."
      />,
    );

    expect(screen.getByText("Every customer, in one place.")).toBeInTheDocument();
  });

  it("links to the roadmap page itself when the surface has no roadmap module", async () => {
    await renderServerWithIntl(
      <PlannedModulePage module={PlannedModules.SETTINGS} heading="Settings" />,
    );

    expect(screen.queryByTestId("planned-module__needs")).toBeNull();
    expect(screen.getByTestId("planned-module__roadmap-link")).toHaveAttribute(
      "href",
      `${Routes.BACKOFFICE}/roadmap`,
    );
  });

  it.each(MODULES)("speaks Spanish throughout for %s", async (_key, module) => {
    speak(Locale.ES);
    await renderServerWithIntl(
      <div lang={Locale.ES}>
        <PlannedModulePage module={module} heading="Facturación" />
      </div>,
      Locale.ES,
    );

    expect(screen.getByTestId("planned-module__status")).toHaveTextContent("Aún no disponible");
    expect(screen.getByTestId("planned-module__roadmap-link")).toHaveAccessibleName(
      "Ver en la hoja de ruta",
    );
    expect(misdeclaredWords()).toEqual([]);
    expect(document.querySelector('[lang="en"]')).toBeNull();
  });

  it("names the module and its needs in Spanish", async () => {
    speak(Locale.ES);
    await renderServerWithIntl(
      <PlannedModulePage module={PlannedModules.INVOICES} heading="Facturación" />,
      Locale.ES,
    );

    const needs = screen.getByRole("region", { name: "Qué incluirá" });
    expect(needs).toHaveTextContent("Capa financiera (núcleo financiero del ERP)");
    expect(within(needs).getAllByRole("listitem").at(1)).toHaveTextContent(
      "Seguir los cobros y los pagos pendientes.",
    );
  });
});
