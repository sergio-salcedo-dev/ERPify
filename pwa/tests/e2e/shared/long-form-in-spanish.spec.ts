import { expect, type Page } from "@playwright/test";
import { test } from "../fixtures/authenticatedTest";
import { withPreferencesOfItsOwn } from "../fixtures/preferences";
import { expectFitsEveryWidth, expectSpanishPage, SPANISH } from "../helpers/spanish-pages";

test.describe("The roadmap, the documentation and the about page in Spanish", () => {
  test.beforeEach(async ({ context, baseURL }) => {
    await withPreferencesOfItsOwn(context);
    await context.addCookies([{ ...SPANISH, url: baseURL }]);
  });

  for (const { path, heading, loaded, names } of [
    {
      path: "/backoffice/roadmap",
      heading: "Hoja de ruta del producto",
      loaded: (page: Page) => page.getByRole("progressbar", { name: "Progreso global" }),
    },
    {
      path: "/backoffice/docs/flow",
      heading: "Cómo funciona ERPify",
      loaded: (page: Page) => page.getByRole("heading", { name: "El viaje de una petición" }),
    },
    {
      path: "/backoffice/about",
      heading: "Qué es ERPify",
      loaded: (page: Page) => page.getByRole("heading", { name: "Contextos delimitados" }),
      names: ".about__model-name",
    },
  ]) {
    test(`${path} speaks Spanish and fits every width`, async ({ page }) => {
      await page.goto(path);
      await expectSpanishPage(page, heading, loaded(page), names);
      await expectFitsEveryWidth(page);
    });
  }

  test("the words of the diagram stay inside their boxes", async ({ page }) => {
    await page.goto("/backoffice/docs/flow");
    const diagram = page.getByRole("img", { name: /^Diagrama del viaje de una petición/ });
    await expect(diagram).toBeVisible();

    const spills = await diagram.evaluate((svg) =>
      [...svg.querySelectorAll("g")].flatMap((node) => {
        const box = node.querySelector("rect")?.getBBox();
        if (!box) return [];
        return [...node.querySelectorAll("text")]
          .filter((text) => text.getBBox().width > box.width - 8)
          .map((text) => text.textContent);
      }),
    );
    expect(await diagram.locator("rect").count()).toBeGreaterThan(5);
    expect(spills).toEqual([]);
  });

  test("a planned page leads to the card of its module", async ({ page }) => {
    await page.goto("/backoffice/invoices");
    await page.getByTestId("planned-module__roadmap-link").click();
    await expect(page).toHaveURL(/\/backoffice\/roadmap#/);

    const card = page.getByTestId("roadmap__module-2.3");
    await expect(card).toBeInViewport();
    await expect(card.getByRole("heading")).toHaveText(
      "Capa financiera (núcleo financiero del ERP)",
    );
  });

  test("the about page leads to the two pages it names", async ({ page }) => {
    for (const [name, url] of [
      [/^Cómo funciona ERPify/, /\/backoffice\/docs\/flow$/],
      [/^Hoja de ruta del producto/, /\/backoffice\/roadmap$/],
    ] as const) {
      await page.goto("/backoffice/about");
      await page.getByRole("main").getByRole("link", { name }).click();
      await expect(page).toHaveURL(url);
      await expect(page.getByRole("heading", { level: 1 })).toHaveText(name);
    }
  });
});
