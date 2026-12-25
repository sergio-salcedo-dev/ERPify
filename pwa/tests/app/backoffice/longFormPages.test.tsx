import { beforeEach, describe, expect, it, vi } from "vitest";
import { screen, within } from "@testing-library/react";
import AboutPage from "@/app/backoffice/about/page";
import { domainContexts, integrationEvents } from "@/app/backoffice/about/_lib/domainModel";
import { definitionOf, domainWords } from "@/app/backoffice/about/_lib/domainWords";
import DocsFlowPage from "@/app/backoffice/docs/flow/page";
import { flows } from "@/app/backoffice/docs/flow/_lib/flows";
import RoadmapPage from "@/app/backoffice/roadmap/page";
import { roadmapModuleAnchor, roadmapPhases } from "@/app/backoffice/roadmap/_lib/roadmap";
import { Locale, SUPPORTED_LOCALES } from "@/context/shared/i18n/domain/Locale";
import { CATALOGUES } from "@/context/shared/i18n/infrastructure/catalogues";
import { renderServerWithIntl } from "../../_intl";
import { flatten } from "../../_catalogues";
import { speak } from "../../_intlServer";
import { misdeclaredWords } from "../../_spokenLanguage";

vi.mock("next-intl/server", () => import("../../_intlServer"));

/** Renders as the root layout does for a reader of that language. */
async function open(Page: () => Promise<React.ReactElement>, locale: Locale): Promise<void> {
  speak(locale);
  await renderServerWithIntl(
    <main lang={locale}>
      <Page />
    </main>,
    locale,
  );
}

/** The outline a screen reader walks: levels only, since the words change with the language. */
function outline(): string[] {
  return screen.getAllByRole("heading").map((heading) => heading.tagName);
}

/** Every link of the page that stays inside it, and whether something answers to it. */
function brokenFragments(): string[] {
  return [...document.querySelectorAll('a[href^="#"]')]
    .map((link) => link.getAttribute("href") ?? "")
    .filter((href) => document.getElementById(href.slice(1)) === null);
}

beforeEach(() => speak(Locale.EN));

const PAGES = [
  ["the roadmap", RoadmapPage, "Product Roadmap", "Hoja de ruta del producto"],
  ["how ERPify works", DocsFlowPage, "How ERPify works", "Cómo funciona ERPify"],
  ["what ERPify is", AboutPage, "What ERPify is", "Qué es ERPify"],
] as const;

describe.each(PAGES)("%s", (_name, Page, english, spanish) => {
  it("is headed in the reader's language", async () => {
    for (const [locale, heading] of [
      [Locale.EN, english],
      [Locale.ES, spanish],
    ] as const) {
      await open(Page, locale);

      expect(screen.getByRole("heading", { level: 1 })).toHaveTextContent(heading);
    }
  });

  it("keeps its outline and its anchors in both languages", async () => {
    await open(Page, Locale.EN);
    const inEnglish = outline();
    expect(brokenFragments()).toEqual([]);

    await open(Page, Locale.ES);
    expect(outline()).toEqual(inEnglish);
    expect(brokenFragments()).toEqual([]);
  });
});

describe("the language of the parts", () => {
  it.each([
    ["the roadmap", RoadmapPage],
    ["how ERPify works", DocsFlowPage],
  ])("%s declares none but the reader's", async (_name, Page) => {
    await open(Page, Locale.ES);

    expect(document.querySelectorAll("[lang]")).toHaveLength(1);
  });

  it("the about page declares English the names of the model, and nothing else", async () => {
    await open(AboutPage, Locale.ES);
    const declared = [...document.querySelectorAll('[lang="en"]')].map((name) => name.textContent);
    const names = [
      ...domainContexts.flatMap(({ name, terms, aggregates }) => [
        ...(name ? [name] : []),
        ...terms,
        ...aggregates,
      ]),
      ...integrationEvents.flatMap(({ emitter, consumers }) =>
        [emitter, consumers].flatMap((name) => (name ? [name] : [])),
      ),
    ];

    expect(names.length).toBeGreaterThan(100);
    expect([...declared].sort()).toEqual([...names].sort());
  });
});

/** A figure on its own, whole or as "3/45 (". */
const FIGURE = /^[\d.,/%\s()]+$/;

describe("the roadmap in Spanish", () => {
  beforeEach(() => open(RoadmapPage, Locale.ES));

  it("writes nothing that is not Spanish, a code or the file it names", () => {
    const codes = roadmapPhases.flatMap(({ modules }) => modules.map(({ code }) => code));

    expect(misdeclaredWords([FIGURE, "roadmap.ts", ...codes])).toEqual([]);
  });

  it("names a module, what it covers, its state and its place", () => {
    const card = within(screen.getByTestId("roadmap__module-2.3"));

    expect(card.getByRole("heading", { level: 3 })).toHaveTextContent(
      "Capa financiera (núcleo financiero del ERP)",
    );
    expect(card.getByText("Necesidades que cubre")).toBeInTheDocument();
    expect(card.getByText("Prioridad: Alta")).toBeInTheDocument();
    expect(card.getByText("Complejidad: Alta")).toBeInTheDocument();
    expect(card.getByText("Contexto: backoffice")).toBeInTheDocument();
    expect(card.getByText("Depende de: 1.4")).toBeInTheDocument();
    expect(card.getAllByRole("listitem").at(4)).toHaveTextContent(
      "Bancos y tesorería (la vertical de referencia) — Bank y BankAccount (ADR bank-bankaccount-modeling) (Hecho)",
    );
    expect(document.getElementById(roadmapModuleAnchor("2.3"))).toBe(
      screen.getByTestId("roadmap__module-2.3"),
    );
  });

  it("names its progress bars and explains its marks", () => {
    expect(screen.getByRole("progressbar", { name: "Progreso global" })).toBeInTheDocument();
    expect(
      screen.getByRole("progressbar", {
        name: "Progreso de la fase 0: Fundación de la plataforma",
      }),
    ).toBeInTheDocument();
    expect(screen.getByText("Hecho", { selector: "li > span" }).parentElement).toHaveTextContent(
      "Hecho = entregado y verificado",
    );
  });
});

describe("how ERPify works, in Spanish", () => {
  beforeEach(() => open(DocsFlowPage, Locale.ES));

  it("writes nothing that is not Spanish or the name of a product or a protocol", () => {
    const names = flows.flatMap(({ diagram }) =>
      [...diagram.nodes, ...diagram.edges].flatMap(({ label }) => (label ? [label] : [])),
    );

    expect(names.length).toBeGreaterThan(5);
    expect(misdeclaredWords(names)).toEqual([]);
  });

  it("names the map, its links and the drawing", () => {
    const map = screen.getByRole("navigation", {
      name: "Mapa del flujo: El viaje de una petición",
    });
    expect(within(map).getAllByRole("link").at(1)).toHaveAttribute(
      "title",
      "Ir al paso 2: Petición HTTP",
    );
    expect(screen.getByRole("img", { name: /^Diagrama del viaje de una petición/ })).toBeVisible();
  });
});

describe("what ERPify is", () => {
  it("writes nothing in Spanish that is not Spanish or an identifier of the model", async () => {
    await open(AboutPage, Locale.ES);
    const identifiers = [
      ...domainContexts.flatMap((context) => [...context.emits, ...context.consumes]),
      ...integrationEvents.flatMap(({ name, payload }) => [name ?? "", payload]),
    ];

    expect(misdeclaredWords([...identifiers, "docs/bounded-contexts.md"])).toEqual([]);
  });

  it("speaks English throughout to an English reader", async () => {
    await open(AboutPage, Locale.EN);
    const card = within(screen.getByTestId("about__context-commercial"));

    for (const label of ["Ubiquitous language", "Emits", "Consumes"]) {
      expect(card.getByText(label)).toBeInTheDocument();
    }
    expect(screen.getByRole("heading", { level: 2, name: "References" })).toBeInTheDocument();
  });

  it("names the tenant as the model does", async () => {
    await open(AboutPage, Locale.EN);

    expect(screen.getByTestId("about__context-organization")).toHaveTextContent(
      "organization.provisioned",
    );
    expect(document.body).not.toHaveTextContent(/company\.registered|companyId/);
  });

  it("leads to the pages it names, by the name each gives itself", async () => {
    await open(AboutPage, Locale.ES);

    expect(screen.getByRole("link", { name: /^Cómo funciona ERPify/ })).toHaveAttribute(
      "href",
      "/backoffice/docs/flow",
    );
    expect(screen.getByRole("link", { name: /^Hoja de ruta del producto/ })).toHaveAttribute(
      "href",
      "/backoffice/roadmap",
    );
  });

  it.each(SUPPORTED_LOCALES)("defines each term with its own words, in %s", async (locale) => {
    speak(locale);
    const words = await domainWords();
    const held: Record<string, { responsibility: string; terms: Record<string, string> }> =
      CATALOGUES[locale].about.contexts;

    for (const { key, terms } of domainContexts) {
      const spoken = words.context({ key });
      const context = held[key.replaceAll(/-(\w)/g, (_, letter: string) => letter.toUpperCase())];

      expect(spoken.responsibility, key).toBe(context?.responsibility);
      expect(Object.keys(spoken.definitions).sort(), key).toEqual([...terms].sort());
      for (const term of terms) {
        const id = `${term.charAt(0).toLowerCase()}${term.slice(1)}`;
        expect(definitionOf(spoken, term), `${key} ${term}`).toBe(context?.terms[id]);
      }
    }
  });

  it("refuses a context or a term nobody described", async () => {
    const words = await domainWords();

    expect(() => words.context({ key: "unheard-of" })).toThrow("unheard-of");
    expect(() => definitionOf(words.context({ key: "commercial" }), "Unheard")).toThrow("Unheard");
  });
});

/** Messages that are nothing but the name of a class, an ADR, an event or a path. */
const SAME_IN_BOTH = [
  "roadmap.modules.events.submodules.dispatcher.note",
  "roadmap.modules.events.submodules.replay.note",
  "roadmap.modules.outbox.submodules.writer.note",
  "roadmap.modules.outbox.submodules.deduplication.note",
  "roadmap.modules.outbox.submodules.serialization.note",
  "roadmap.modules.api.submodules.criteria.note",
  "roadmap.modules.api.submodules.sorting.note",
  "roadmap.modules.api.submodules.responses.note",
  "roadmap.modules.api.submodules.dto.note",
  "roadmap.modules.security.submodules.rbac.note",
  "roadmap.modules.authentication.submodules.onboarding.note",
  "roadmap.modules.authentication.submodules.reset.note",
  "roadmap.modules.images.submodules.deletion.note",
  "roadmap.modules.costAllocation.submodules.drivers.note",
  "roadmap.modules.portals.submodules.shell.note",
  "roadmap.modules.commissions.submodules.triggers.note",
  "roadmap.modules.assurance.submodules.gates.note",
];

describe("the Spanish of the long texts", () => {
  it("is never the English left in place, but where the message is only a name", () => {
    const messagesOf = (locale: Locale): Map<string, string> =>
      new Map(
        (["roadmap", "flow", "about"] as const).flatMap((namespace) => [
          ...flatten(namespace, CATALOGUES[locale][namespace]).messages,
        ]),
      );
    const [english, spanish] = [messagesOf(Locale.EN), messagesOf(Locale.ES)];
    const same = [...english].filter(([key, text]) => spanish.get(key) === text);

    expect(english.size).toBeGreaterThan(500);
    expect(same.map(([key]) => key).sort()).toEqual([...SAME_IN_BOTH].sort());
  });
});
