import { describe, it, expect, beforeEach, vi } from "vitest";
import { fireEvent, render, screen, waitFor, within } from "@testing-library/react";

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

function renderPage() {
  render(
    <AuthProvider>
      <SessionProbe />
      <OrganizationPage />
    </AuthProvider>,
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

  it("shows skeletons while both reads are in flight", async () => {
    me.mockResolvedValue(ADMIN);
    profile.mockReturnValue(new Promise(() => {}));
    members.mockReturnValue(new Promise(() => {}));

    renderPage();

    expect(await screen.findByTestId("organization-profile__skeleton")).toBeInTheDocument();
    expect(screen.getByTestId("organization-members__skeleton")).toBeInTheDocument();
  });

  it("announces an empty member list instead of a table", async () => {
    me.mockResolvedValue(ADMIN);
    members.mockResolvedValue(page([]));

    renderPage();

    expect(await screen.findByText("No members yet")).toBeInTheDocument();
    expect(screen.queryByTestId("organization-members")).not.toBeInTheDocument();
  });

  it("keeps the members when the profile fails, and re-reads the profile on retry", async () => {
    me.mockResolvedValue(ADMIN);
    profile
      .mockRejectedValueOnce(problem(404, "organization-not-found"))
      .mockResolvedValueOnce(ORGANIZATION);

    renderPage();

    const retry = await screen.findByTestId("organization-profile__retry");
    expect(await screen.findByTestId(ROW)).toBeInTheDocument();

    fireEvent.click(retry);

    expect(await screen.findByTestId("organization-profile__name")).toHaveTextContent("ERPify");
    expect(profile).toHaveBeenCalledTimes(2);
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

  it("starts over from the first page when a followed link answers with no members", async () => {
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
