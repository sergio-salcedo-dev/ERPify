import { expect, test, type BrowserContext } from "@playwright/test";
import type { ApiResponseBody } from "@/context/shared/http-client/infrastructure/apiContract.generated";
import { OrganizationsApi } from "../fixtures/organizations-api";
import { expectNoSidewaysScroll } from "../helpers/spanish-pages";

/**
 * The record of an audit entry on a narrow phone, against a server played by the test, so that the entry holds the
 * longest values there are: whether they fit is laid out by a browser, and the unit suite has no layout.
 */
test.use({
  storageState: { cookies: [], origins: [] },
  viewport: { width: 375, height: 667 },
  hasTouch: true,
});

type Detail = ApiResponseBody<"backoffice_audit_event_detail", 200>["data"];

const UNBROKEN = "construcciones-y-pavimentos-del-noroeste-".repeat(5);

const DETAIL: Detail = {
  id: "019f0691-2b5b-731e-9509-3470576159d6",
  occurredOn: "2026-06-12T12:04:31.118402+00:00",
  level: "change",
  action: "SECOND_FACTOR_RESET_ADMINISTRATORS_ALERTED",
  actorType: "user",
  actorId: "019f0427-61f7-71d6-ae8f-b91d41227c29",
  correlationId: "019f0691-2aeb-7377-ba2d-1c9666c9ab90",
  resourceType: "BankAccountEvidence",
  resourceId: "019f0360-f3a4-7864-b0cc-0d41a56bf855",
  actorErased: false,
  resourceErased: false,
  metadata: {
    operation: "UPDATED",
    changes: { name: { old: UNBROKEN, new: `${UNBROKEN}nuevo` } },
    route: UNBROKEN,
  },
};

async function serve(context: BrowserContext): Promise<void> {
  await new OrganizationsApi(["Norte"]).install(context);
  // The last route installed is asked first, and what it does not answer falls back to the one above.
  await context.route("**/api/v1/me", async (route) => {
    const person: ApiResponseBody<"iam_me", 200>["data"] = {
      id: "0190a000-0000-7000-8000-0000000000aa",
      email: "ada@erpify.test",
      roles: ["ADMIN"],
      permissions: ["auditTrail.read"],
      hasAvatar: false,
      secondFactorEnabled: false,
      sessionTag: "session-1",
      memberships: [],
      chooseOrganization: false,
    };
    await route.fulfill({ json: { data: person } });
  });
  await context.route("**/api/v1/backoffice/audit/timeline?*", async (route) => {
    const { metadata: _metadata, ...row } = DETAIL;
    await route.fulfill({
      json: {
        data: [row],
        pagination: { hasNext: false, hasPrev: false, count: 1, links: { next: null, prev: null } },
      },
    });
  });
  await context.route(`**/api/v1/backoffice/audit/events/${DETAIL.id}`, (route) =>
    route.fulfill({ json: { data: DETAIL } }),
  );
}

test("the record of an audit entry does not scroll sideways at 375 px", async ({
  page,
  context,
}) => {
  await serve(context);
  await page.goto("/backoffice/audit");
  await page.getByTestId(`audit-timeline__row-${DETAIL.id}`).locator("td").first().click();

  const drawer = page.getByTestId("audit-entry-drawer");
  await expect(drawer.getByTestId("audit-entry-drawer__diff")).toBeVisible();
  await expectNoSidewaysScroll(page);

  // Nothing inside scrolls sideways either, but for a block that says it does: it holds its own content.
  const overflowing = await drawer.evaluate((sheet) =>
    [sheet, ...sheet.querySelectorAll("*")]
      .filter((element) => {
        const { overflowX } = getComputedStyle(element);
        return (
          (overflowX === "auto" || overflowX === "scroll") &&
          element.scrollWidth > element.clientWidth
        );
      })
      .map((element) => `${element.tagName} ${element.className}`),
  );
  expect(overflowing).toEqual([]);
});
