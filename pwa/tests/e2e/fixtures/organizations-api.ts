import type { BrowserContext, Route } from "@playwright/test";
import type { ApiResponseBody } from "@/context/shared/http-client/infrastructure/apiContract.generated";
import { SAMPLE_BANK_A, type BankFixture } from "./banks-api";

type Me = ApiResponseBody<"iam_me", 200>["data"];

const PERSON: Omit<Me, "memberships" | "chooseOrganization" | "sessionTag"> = {
  id: "0190a000-0000-7000-8000-0000000000aa",
  email: "ada@erpify.test",
  roles: ["VIEWER"],
  permissions: ["bank:read", "bank:write"],
  hasAvatar: false,
  secondFactorEnabled: false,
};

/** How the next switch is answered, when not as the server would. */
export type SwitchFailure = "offline" | "gone" | "signed-out" | "lost-answer";

/**
 * A server that knows one person of several organizations: which one the browser's session is in, and the banks of
 * each, one bank per organization and named after it. Two pages of one context share it, as two tabs share a cookie.
 */
export class OrganizationsApi {
  private active = 0;
  private session = 1;
  private signedIn = true;
  switches = 0;
  /** Between the server's change of session and its answer. */
  afterSwitch: Promise<void> = Promise.resolve();
  owesChoice: boolean;
  failure: SwitchFailure | null = null;
  /** Held answers of the switch, so a test can look at the wait. */
  private gate: Promise<void> = Promise.resolve();
  /** Held answers of everything asked for a page, so a test can have them arrive around a switch. */
  private reads: Promise<void> = Promise.resolve();
  private names: string[];

  constructor(names: readonly string[], options: { owesChoice?: boolean } = {}) {
    this.names = [...names];
    this.owesChoice = options.owesChoice ?? false;
  }

  get activeName(): string {
    return this.names[this.active] ?? "";
  }

  /** The switch waits from now on until the returned function is called. */
  holdSwitches(): () => void {
    let release!: () => void;
    this.gate = new Promise((resolve) => (release = resolve));
    return release;
  }

  /** What a page reads waits from now on, still under the session it was asked with. */
  holdReads(): () => void {
    let release!: () => void;
    this.reads = new Promise((resolve) => (release = resolve));
    return release;
  }

  async install(context: BrowserContext): Promise<void> {
    await context.route(
      (url) => url.pathname.startsWith("/api/") || url.pathname.startsWith("/.well-known/"),
      (route) => this.answer(route),
    );
  }

  private get tag(): string {
    return `session-${this.session}`;
  }

  private memberships(): NonNullable<Me["memberships"]> {
    return this.names.map((organizationName, index) => ({
      id: `0190a001-0000-7000-8000-${String(index + 1).padStart(12, "0")}`,
      organizationName,
      active: index === this.active,
    }));
  }

  private bank(): BankFixture {
    return { ...SAMPLE_BANK_A, name: `Banco de ${this.activeName}` };
  }

  private async answer(route: Route): Promise<void> {
    const request = route.request();
    const { pathname } = new URL(request.url());
    if (!this.signedIn) return problem(route, 401, "session-expired");
    // The switch is not refused as stale: of two tabs, the last one wins.
    if (pathname === "/api/v1/sessions/switch-organization") return this.switch(route);
    const sent = request.headers()["x-session-tag"];
    if (sent !== undefined && sent !== this.tag) {
      return problem(route, 409, "active-membership-changed");
    }

    if (pathname === "/api/v1/me") {
      return json(route, {
        data: {
          ...PERSON,
          sessionTag: this.tag,
          memberships: this.memberships(),
          chooseOrganization: this.owesChoice,
        },
      });
    }
    const askedUnder = this.session;
    await this.reads;
    if (askedUnder !== this.session) return problem(route, 401, "session-expired");
    if (pathname === "/api/v1/backoffice/banks" && request.method() === "GET") {
      return json(route, {
        data: [this.bank()],
        pagination: { hasNext: false, hasPrev: false, count: 1, links: { next: null, prev: null } },
      });
    }
    return problem(route, 404, "not-found");
  }

  private async switch(route: Route): Promise<void> {
    this.switches += 1;
    await this.gate;
    const failure = this.failure;
    this.failure = null;
    if (failure === "offline") return route.abort("internetdisconnected");
    if (failure === "signed-out") {
      this.signedIn = false;
      return problem(route, 401, "session-expired");
    }
    const { membershipId } = route.request().postDataJSON() as { membershipId: string };
    if (failure === "gone") {
      this.names = this.names.filter((_, i) => this.memberships()[i]?.id !== membershipId);
      return problem(route, 404, "membership-not-found");
    }
    const chosen = this.memberships().findIndex(({ id }) => id === membershipId);
    if (chosen !== this.active) this.session += 1;
    this.active = chosen;
    this.owesChoice = false;
    if (failure === "lost-answer") {
      // The old session is over and the cookie of the new one was in the answer.
      this.signedIn = false;
      return route.abort("connectionreset");
    }
    await this.afterSwitch;
    return route.fulfill({ status: 204 });
  }
}

function json(route: Route, body: unknown): Promise<void> {
  return route.fulfill({
    status: 200,
    contentType: "application/json",
    body: JSON.stringify(body),
  });
}

function problem(route: Route, status: number, type: string): Promise<void> {
  const body = {
    type,
    title: `Refused: ${type}`,
    status,
    instance: "0190ffff-aaaa-7bbb-8ccc-0d1e2f3a4b5c",
    "correlation-id": "0190ffff-aaaa-7bbb-8ccc-0d1e2f3a4b5d",
  };
  return route.fulfill({
    status,
    contentType: "application/problem+json",
    body: JSON.stringify(body),
  });
}
