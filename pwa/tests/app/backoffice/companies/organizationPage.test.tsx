import { describe, it, expect, beforeEach, vi } from "vitest";
import { fireEvent, screen, waitFor, within } from "@testing-library/react";
import { renderWithIntl } from "../../../_intl";
import { misdeclaredWords } from "../../../_spokenLanguage";

const profile = vi.hoisted(() => vi.fn());
const members = vi.hoisted(() => vi.fn());
const followMembers = vi.hoisted(() => vi.fn());
const me = vi.hoisted(() => vi.fn());

// Both halves of the page read through the container, and so does the `Can` gate (the session is hydrated
// from `/me`). Dispatch by token and throw on an unknown one: the read call sites turn an exception into an
// error state, so a silently mis-stubbed token would let a "no request was issued" assertion pass for the
// wrong reason.
vi.mock("@/context/shared/dependency-injection/infrastructure/Container", () => ({
  container: {
    get: (token: string) => {
      if (token === "BackOfficeOrganizationRepository") return { profile, members, followMembers };
      if (token === "IdentityRepository") return { me: (...args: unknown[]) => me(...args) };
      if (token === "SessionsRepository") return { revokeCurrent: vi.fn() };
      throw new Error(`Unexpected container token: ${token}`);
    },
  },
}));

vi.mock("next/navigation", () => ({
  useRouter: () => ({ push: vi.fn(), refresh: vi.fn(), back: vi.fn() }),
  usePathname: () => "/backoffice/companies",
}));

import OrganizationPage from "@/app/backoffice/companies/page";
import { AuthProvider } from "@/context/shared/access/infrastructure/ui/AuthProvider";
import { useSession } from "@/context/shared/access/application/useSession";
import { Permission } from "@/context/shared/access/domain/Permission";
import { Role } from "@/context/shared/access/domain/Role";
import { UserStatus } from "@/context/shared/access/domain/UserStatus";
import { Locale } from "@/context/shared/i18n/domain/Locale";
import { HttpError } from "@/context/shared/http-client/domain/HttpError";
import type { Identity } from "@/context/shared/access/domain/Identity";
import type { OrganizationMember } from "@/context/backoffice/organization/domain/OrganizationMember";

const ADMIN: Identity = {
  id: "0190ffff-aaaa-7bbb-8ccc-0d1e2f3a4b5c",
  email: "admin@erpify.test",
  status: UserStatus.ACTIVE,
  roles: [Role.ADMIN],
  permissions: [Permission.ORGANIZATION_READ, Permission.USERS_READ],
};

// A viewer reads the organization and is refused the people in it.
const VIEWER: Identity = {
  id: "0190ffff-aaaa-7bbb-8ccc-0d1e2f3a4b5d",
  email: "viewer@erpify.test",
  status: UserStatus.ACTIVE,
  roles: [Role.VIEWER],
  permissions: [Permission.ORGANIZATION_READ],
};

const AUDIT_READER: Identity = {
  id: "0190ffff-aaaa-7bbb-8ccc-0d1e2f3a4b5e",
  email: "auditor@erpify.test",
  status: UserStatus.ACTIVE,
  roles: [Role.AUDIT_READER],
  permissions: [],
};

const SUSPENDED_ADMIN: Identity = {
  ...ADMIN,
  email: "suspended@erpify.test",
  status: UserStatus.SUSPENDED,
};

const ORGANIZATION = {
  id: "0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a50",
  name: "ERPify",
  createdAt: "2026-07-01T10:00:00+00:00",
  updatedAt: "2026-07-01T10:00:00+00:00",
};

// The id carries characters a path segment must escape, so the link assertion proves the encoding rather
// than restating a UUID that needs none.
const MEMBER: OrganizationMember = {
  userId: "0190a1b2 c3d4/7e5f",
  email: "member@erpify.test",
  status: UserStatus.INVITED,
  roles: [Role.EDITOR],
  joinedAt: "2026-07-02T10:00:00+00:00",
};

const SECOND_MEMBER: OrganizationMember = {
  userId: "0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a67",
  email: "second@erpify.test",
  status: UserStatus.ACTIVE,
  roles: [Role.VIEWER],
  joinedAt: "2026-07-03T10:00:00+00:00",
};

const NEXT_LINK = "/api/v1/organization/members?limit=25&after=opaque";
const ROW = `organization-members__row-${MEMBER.userId}`;
const NO_SESSION = "none";

function SessionProbe() {
  const { session } = useSession();
  return <span data-testid="probe">{session?.user.email ?? NO_SESSION}</span>;
}

function renderPage(locale: Locale = Locale.EN) {
  renderWithIntl(
    <div lang={locale}>
      <AuthProvider>
        <SessionProbe />
        <OrganizationPage />
      </AuthProvider>
    </div>,
    locale,
  );
}

function page(items: OrganizationMember[], next: string | null = null, prev: string | null = null) {
  return {
    items,
    hasNext: next !== null,
    hasPrev: prev !== null,
    count: null,
    links: { next, prev },
  };
}

function problem(status: number, type: string) {
  return new HttpError({
    type,
    title: "The organization could not be read",
    status,
    detail: "Try again.",
    instance: "0190ffff-0000-7000-8000-000000000001",
    "correlation-id": "0190ffff-0000-7000-8000-000000000002",
  });
}

describe("OrganizationPage", () => {
  beforeEach(() => {
    vi.clearAllMocks();
    profile.mockResolvedValue(ORGANIZATION);
    members.mockResolvedValue(page([MEMBER]));
  });

  it("shows the profile and the members to a session holding both permissions", async () => {
    me.mockResolvedValue(ADMIN);

    renderPage();

    expect(await screen.findByTestId("organization-profile__name")).toHaveTextContent("ERPify");
    expect(screen.getByTestId("organization-profile__id")).toHaveTextContent(ORGANIZATION.id);
    expect(await screen.findByTestId(ROW)).toBeInTheDocument();
    expect(screen.getByTestId(`organization-members__status-${MEMBER.userId}`)).toHaveTextContent(
      "Invited",
    );
    expect(screen.getByTestId(`organization-members__roles-${MEMBER.userId}`)).toHaveTextContent(
      "Editor",
    );
    expect(profile).toHaveBeenCalledTimes(1);
    expect(members).toHaveBeenCalledTimes(1);
    expect(members).toHaveBeenCalledWith(25);
  });

  it("links each member to its user detail, with the id escaped as a path segment", async () => {
    me.mockResolvedValue(ADMIN);

    renderPage();

    const link = await screen.findByTestId(`organization-members__link-${MEMBER.userId}`);
    expect(link).toHaveAttribute("href", "/backoffice/users/0190a1b2%20c3d4%2F7e5f");
    expect(link).toHaveTextContent(MEMBER.email);
    expect(link).not.toHaveAttribute("title");
  });

  it("names the users register as where members are managed, and links to it", async () => {
    me.mockResolvedValue(ADMIN);

    renderPage();

    expect(await screen.findByTestId("organization__users-link")).toHaveAttribute(
      "href",
      "/backoffice/users",
    );
  });

  it("shows the profile and asks for no member when the session may not read the users", async () => {
    me.mockResolvedValue(VIEWER);

    renderPage();

    expect(await screen.findByTestId("organization-profile__name")).toHaveTextContent("ERPify");
    expect(screen.getByText("Members are restricted")).toBeInTheDocument();
    expect(screen.queryByTestId("organization__users-link")).not.toBeInTheDocument();
    expect(members).not.toHaveBeenCalled();
  });

  it("issues no request when the authenticated session may not read the organization", async () => {
    me.mockResolvedValue(AUDIT_READER);

    renderPage();

    expect(await screen.findByTestId("probe")).toHaveTextContent(AUDIT_READER.email);
    expect(await screen.findByText("Access denied")).toBeInTheDocument();
    expect(profile).not.toHaveBeenCalled();
    expect(members).not.toHaveBeenCalled();
  });

  it("issues no request when the session holds the permissions but is not active", async () => {
    me.mockResolvedValue(SUSPENDED_ADMIN);

    renderPage();

    expect(await screen.findByTestId("probe")).toHaveTextContent(SUSPENDED_ADMIN.email);
    expect(await screen.findByText("Access denied")).toBeInTheDocument();
    expect(profile).not.toHaveBeenCalled();
    expect(members).not.toHaveBeenCalled();
  });

  it("shows the profile skeleton and asks for no member until the profile has answered", async () => {
    me.mockResolvedValue(ADMIN);
    profile.mockReturnValue(new Promise(() => {}));

    renderPage();

    expect(await screen.findByTestId("organization-profile__skeleton")).toBeInTheDocument();
    expect(screen.queryByTestId("organization__members")).not.toBeInTheDocument();
    expect(members).not.toHaveBeenCalled();
  });

  it("shows the member skeleton while the first page is in flight", async () => {
    me.mockResolvedValue(ADMIN);
    members.mockReturnValue(new Promise(() => {}));

    renderPage();

    expect(await screen.findByTestId("organization-members__skeleton")).toBeInTheDocument();
  });

  it("announces an empty member list instead of a table", async () => {
    me.mockResolvedValue(ADMIN);
    members.mockResolvedValue(page([]));

    renderPage();

    expect(await screen.findByText("No members yet")).toBeInTheDocument();
    expect(screen.queryByTestId("organization-members")).not.toBeInTheDocument();
  });

  it("still lists the members when the profile fails for another reason, and re-reads the profile on retry", async () => {
    me.mockResolvedValue(ADMIN);
    profile
      .mockRejectedValueOnce(problem(503, "service-unavailable"))
      .mockResolvedValueOnce(ORGANIZATION);

    renderPage();

    const retry = await screen.findByTestId("organization-profile__retry");
    expect(await screen.findByTestId(ROW)).toBeInTheDocument();

    fireEvent.click(retry);

    expect(screen.getByTestId(ROW)).toBeInTheDocument();
    expect(await screen.findByTestId("organization-profile__name")).toHaveTextContent("ERPify");
    expect(profile).toHaveBeenCalledTimes(2);
    expect(members).toHaveBeenCalledTimes(1);
  });

  it("shows the server's refusal when the session's permissions are stale and the members answer 403", async () => {
    me.mockResolvedValue(ADMIN);
    members.mockRejectedValue(problem(403, "forbidden"));

    renderPage();

    expect(await screen.findByTestId("organization-members__retry")).toBeInTheDocument();
    expect(
      within(screen.getByTestId("organization__members")).getByText(
        "The organization could not be read",
      ),
    ).toBeInTheDocument();
    expect(screen.getByTestId("organization-profile__name")).toHaveTextContent("ERPify");
  });

  it("keeps the profile when the members fail, and re-reads the members on retry", async () => {
    me.mockResolvedValue(ADMIN);
    members.mockRejectedValueOnce(new Error("network down")).mockResolvedValueOnce(page([MEMBER]));

    renderPage();

    fireEvent.click(await screen.findByTestId("organization-members__retry"));

    expect(await screen.findByTestId(ROW)).toBeInTheDocument();
    expect(screen.getByTestId("organization-profile__name")).toHaveTextContent("ERPify");
    expect(members).toHaveBeenCalledTimes(2);
  });

  it("follows the server's next link verbatim and its previous link back", async () => {
    me.mockResolvedValue(ADMIN);
    members.mockResolvedValue(page([MEMBER], NEXT_LINK));
    followMembers.mockResolvedValue(
      page([SECOND_MEMBER], null, "/api/v1/organization/members?before=opaque"),
    );

    renderPage();
    await screen.findByTestId(ROW);

    const pagination = screen.getByTestId("organization-members-pagination");
    expect(within(pagination).getByTestId("organization-members-pagination__prev")).toBeDisabled();

    fireEvent.click(within(pagination).getByTestId("organization-members-pagination__next"));

    expect(
      await screen.findByTestId(`organization-members__row-${SECOND_MEMBER.userId}`),
    ).toBeInTheDocument();
    expect(followMembers).toHaveBeenCalledWith(NEXT_LINK);
    expect(screen.getByTestId("organization-members-pagination__next")).toBeDisabled();

    fireEvent.click(screen.getByTestId("organization-members-pagination__prev"));

    await waitFor(() => {
      expect(followMembers).toHaveBeenLastCalledWith("/api/v1/organization/members?before=opaque");
    });
  });

  it("starts over from the first page when a followed link answers with no members and leads nowhere", async () => {
    me.mockResolvedValue(ADMIN);
    members
      .mockResolvedValueOnce(page([MEMBER], NEXT_LINK))
      .mockResolvedValueOnce(page([SECOND_MEMBER]));
    followMembers.mockResolvedValue(page([]));

    renderPage();
    await screen.findByTestId(ROW);
    fireEvent.click(screen.getByTestId("organization-members-pagination__next"));

    expect(
      await screen.findByTestId(`organization-members__row-${SECOND_MEMBER.userId}`),
    ).toBeInTheDocument();
    expect(screen.queryByText("No members yet")).not.toBeInTheDocument();
    expect(members).toHaveBeenCalledTimes(2);
  });

  it("starts over by itself, once, when the API refuses the cursor of a followed link", async () => {
    me.mockResolvedValue(ADMIN);
    members
      .mockResolvedValueOnce(page([MEMBER], NEXT_LINK))
      .mockResolvedValueOnce(page([SECOND_MEMBER]));
    followMembers.mockRejectedValue(problem(422, "invalid-cursor"));

    renderPage();
    await screen.findByTestId(ROW);
    fireEvent.click(screen.getByTestId("organization-members-pagination__next"));

    expect(
      await screen.findByTestId(`organization-members__row-${SECOND_MEMBER.userId}`),
    ).toBeInTheDocument();
    expect(screen.queryByTestId("organization-members__retry")).not.toBeInTheDocument();
    expect(followMembers).toHaveBeenCalledTimes(1);
    expect(members).toHaveBeenCalledTimes(2);
  });

  it("keeps Next available on a page shorter than its limit, and on one with no rows at all", async () => {
    me.mockResolvedValue(ADMIN);
    members.mockResolvedValue(page([MEMBER], NEXT_LINK));
    followMembers.mockResolvedValue(page([], "/api/v1/organization/members?after=further", "/p"));

    renderPage();
    await screen.findByTestId(ROW);
    expect(screen.getByTestId("organization-members-pagination__next")).toBeEnabled();

    fireEvent.click(screen.getByTestId("organization-members-pagination__next"));

    expect(await screen.findByTestId("organization-members__empty-page")).toBeInTheDocument();
    expect(screen.getByTestId("organization-members-pagination__next")).toBeEnabled();
    expect(screen.getByTestId("organization-members-pagination__prev")).toBeEnabled();
    expect(members).toHaveBeenCalledTimes(1);
  });

  it("returns to the first page, not to the dead link, when retrying after a followed link failed", async () => {
    me.mockResolvedValue(ADMIN);
    members.mockResolvedValue(page([MEMBER], NEXT_LINK));
    followMembers.mockRejectedValue(new Error("gone"));

    renderPage();
    await screen.findByTestId(ROW);
    fireEvent.click(screen.getByTestId("organization-members-pagination__next"));
    fireEvent.click(await screen.findByTestId("organization-members__retry"));

    expect(await screen.findByTestId(ROW)).toBeInTheDocument();
    expect(members).toHaveBeenCalledTimes(2);
    expect(followMembers).toHaveBeenCalledTimes(1);
  });

  it("keeps the rows and the focus on the pressed control while a page turn is in flight", async () => {
    me.mockResolvedValue(ADMIN);
    members.mockResolvedValue(page([MEMBER], NEXT_LINK));
    let arrive: (value: unknown) => void = () => {};
    followMembers.mockReturnValue(
      new Promise((resolve) => {
        arrive = resolve;
      }),
    );

    renderPage();
    await screen.findByTestId(ROW);
    const next = screen.getByTestId("organization-members-pagination__next");
    next.focus();
    fireEvent.click(next);

    await waitFor(() => {
      expect(followMembers).toHaveBeenCalledTimes(1);
    });
    expect(screen.getByTestId(ROW)).toBeInTheDocument();
    expect(screen.queryByTestId("organization-members__skeleton")).not.toBeInTheDocument();
    expect(screen.getByTestId("organization-members__page")).toHaveAttribute("aria-busy", "true");

    arrive(page([SECOND_MEMBER], "/api/v1/organization/members?after=third", "/p"));

    expect(
      await screen.findByTestId(`organization-members__row-${SECOND_MEMBER.userId}`),
    ).toBeInTheDocument();
    expect(screen.getByTestId("organization-members-pagination__next")).toHaveFocus();
    expect(screen.getByTestId("organization-members__page")).toHaveAttribute("aria-busy", "false");
  });

  it("keeps the focus in the part that is read again when its retry leaves with the error", async () => {
    me.mockResolvedValue(ADMIN);
    profile
      .mockRejectedValueOnce(problem(503, "service-unavailable"))
      .mockReturnValueOnce(new Promise(() => {}));
    members
      .mockRejectedValueOnce(problem(503, "service-unavailable"))
      .mockReturnValueOnce(new Promise(() => {}));
    renderPage();

    const retryMembers = await screen.findByTestId("organization-members__retry");
    retryMembers.focus();
    fireEvent.click(retryMembers);
    expect(screen.getByRole("region", { name: "Members" })).toHaveFocus();

    const retryProfile = screen.getByTestId("organization-profile__retry");
    retryProfile.focus();
    fireEvent.click(retryProfile);
    expect(screen.getByTestId("organization__profile")).toHaveFocus();
  });

  it("discards a slow first page that resolves after the page size changed", async () => {
    me.mockResolvedValue(ADMIN);
    let arriveLate: (value: unknown) => void = () => {};
    members
      .mockResolvedValueOnce(page([MEMBER]))
      .mockReturnValueOnce(
        new Promise((resolve) => {
          arriveLate = resolve;
        }),
      )
      .mockResolvedValueOnce(page([SECOND_MEMBER]));

    renderPage();
    await screen.findByTestId(ROW);
    const size = screen.getByTestId("organization-members-pagination__page-size");
    fireEvent.change(size, { target: { value: "50" } });
    fireEvent.change(size, { target: { value: "100" } });

    expect(
      await screen.findByTestId(`organization-members__row-${SECOND_MEMBER.userId}`),
    ).toBeInTheDocument();

    arriveLate(page([MEMBER]));
    await new Promise((resolve) => setTimeout(resolve, 0));

    expect(screen.queryByTestId(ROW)).not.toBeInTheDocument();
    expect(members).toHaveBeenLastCalledWith(100);
  });

  it("shows a role or a status this build does not know as its raw token, never as an empty badge", async () => {
    me.mockResolvedValue(ADMIN);
    members.mockResolvedValue(
      page([{ ...MEMBER, status: "ARCHIVED" as UserStatus, roles: ["OWNER" as Role] }]),
    );

    renderPage();

    expect(
      await screen.findByTestId(`organization-members__status-${MEMBER.userId}`),
    ).toHaveTextContent("ARCHIVED");
    expect(screen.getByTestId(`organization-members__roles-${MEMBER.userId}`)).toHaveTextContent(
      "OWNER",
    );
  });

  it("never folds the administrator role into the overflow count", async () => {
    me.mockResolvedValue(ADMIN);
    members.mockResolvedValue(page([{ ...MEMBER, roles: [Role.VIEWER, Role.EDITOR, Role.ADMIN] }]));

    renderPage();

    const roles = await screen.findByTestId(`organization-members__roles-${MEMBER.userId}`);
    expect(roles).toHaveTextContent("Admin");
    expect(roles).toHaveTextContent("+1");
    expect(roles).not.toHaveTextContent("Viewer");
  });

  it("returns to the first page when the page size changes", async () => {
    me.mockResolvedValue(ADMIN);
    members.mockResolvedValue(page([MEMBER], NEXT_LINK));
    followMembers.mockResolvedValue(page([SECOND_MEMBER]));

    renderPage();
    await screen.findByTestId(ROW);
    fireEvent.click(screen.getByTestId("organization-members-pagination__next"));
    await screen.findByTestId(`organization-members__row-${SECOND_MEMBER.userId}`);

    fireEvent.change(screen.getByTestId("organization-members-pagination__page-size"), {
      target: { value: "50" },
    });

    await waitFor(() => {
      expect(members).toHaveBeenLastCalledWith(50);
    });
    expect(followMembers).toHaveBeenCalledTimes(1);
  });
});

describe("OrganizationPage in Spanish", () => {
  /** What the page shows of the people and the organization themselves, which no language translates. */
  const DATA = [
    /@erpify\.test$/,
    NO_SESSION,
    ORGANIZATION.name,
    ORGANIZATION.id,
    // A date is written by the locale's own formatter, whose words are nobody's copy.
    /^\d{1,2} (de )?\p{L}+/u,
    /^hace /,
  ];

  beforeEach(() => {
    vi.clearAllMocks();
    profile.mockResolvedValue(ORGANIZATION);
    members.mockResolvedValue(page([MEMBER], NEXT_LINK));
    me.mockResolvedValue(ADMIN);
  });

  it("speaks Spanish throughout, and says where members are managed in one sentence", async () => {
    renderPage(Locale.ES);
    await screen.findByTestId(ROW);

    expect(screen.getByRole("heading", { level: 1 })).toHaveTextContent("Mi organización");
    const register = screen.getByRole("link", { name: "registro de usuarios" });
    expect(register).toHaveAttribute("href", "/backoffice/users");
    expect(register.parentElement).toHaveTextContent(
      "Los miembros se invitan, se suspenden y se suprimen en el registro de usuarios.",
    );
    expect(screen.getByRole("table", { name: "Miembros de la organización" })).toBeInTheDocument();
    expect(screen.getAllByRole("columnheader").map((header) => header.textContent)).toEqual([
      "Correo electrónico",
      "Roles",
      "Estado",
      "Incorporación",
    ]);
    expect(screen.getByRole("navigation", { name: "Paginación de miembros" })).toBeInTheDocument();
    expect(misdeclaredWords(DATA)).toEqual([]);
  });

  it.each([
    ["no permission", () => me.mockResolvedValue(AUDIT_READER), "Acceso denegado"],
    [
      "no sight of the members",
      () => me.mockResolvedValue(VIEWER),
      "El acceso a los miembros está restringido",
    ],
    ["no member", () => members.mockResolvedValue(page([])), "Aún no hay miembros"],
  ])("explains %s in Spanish", async (_case, arrange, heading) => {
    arrange();
    renderPage(Locale.ES);

    expect(await screen.findByText(heading)).toBeInTheDocument();
    expect(misdeclaredWords(DATA)).toEqual([]);
  });

  it("names both retries by what they ask for again", async () => {
    profile.mockRejectedValue(new Error("down"));
    members.mockRejectedValue(new Error("down"));
    renderPage(Locale.ES);

    expect(await screen.findByTestId("organization-profile__retry")).toHaveAccessibleName(
      "Reintentar la carga de la organización",
    );
    expect(await screen.findByTestId("organization-members__retry")).toHaveAccessibleName(
      "Reintentar la carga de los miembros",
    );
  });

  it("says a turned page holds nobody", async () => {
    followMembers.mockResolvedValue(page([], "/api/v1/organization/members?after=further", "/p"));
    renderPage(Locale.ES);
    await screen.findByTestId(ROW);
    fireEvent.click(screen.getByTestId("organization-members-pagination__next"));

    expect(await screen.findByTestId("organization-members__empty-page")).toHaveTextContent(
      "No hay miembros en esta página.",
    );
  });
});
