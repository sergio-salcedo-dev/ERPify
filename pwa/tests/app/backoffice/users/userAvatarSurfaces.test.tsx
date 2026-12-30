import { describe, expect, it, vi } from "vitest";
import { screen } from "@testing-library/react";
import { renderWithIntl } from "../../../_intl";
import { UsersCards } from "@/app/backoffice/users/_components/UsersCards";
import { UsersStackedList } from "@/app/backoffice/users/_components/UsersStackedList";
import { UsersTable } from "@/app/backoffice/users/_components/UsersTable";
import { User } from "@/context/backoffice/user/domain/User";
import { Role } from "@/context/shared/access/domain/Role";
import { UserStatus } from "@/context/shared/access/domain/UserStatus";
import { WithSession, sessionWith } from "../banks/_session";

/**
 * Every list surface shows a user's avatar beside the email, keyed by the row id. A row that says it
 * holds none shows the initials monogram and issues no image read: a list is a fan-out of one read per
 * held avatar, never per row.
 */

vi.mock("next/navigation", () => ({
  useRouter: () => ({ push: vi.fn(), refresh: vi.fn(), back: vi.fn() }),
  usePathname: () => "/backoffice/users",
}));

function user(id: string, email: string, hasAvatar: boolean): User {
  return new User(
    id,
    email,
    UserStatus.ACTIVE,
    [Role.VIEWER],
    "2026-07-01T10:00:00+00:00",
    "2026-07-02T11:00:00+00:00",
    hasAvatar,
  );
}

const HOLDER = user("0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a5c", "ada@erpify.test", true);
const NONE = user("0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a5d", "grace@erpify.test", false);
const noop = () => undefined;

function inSession(ui: React.ReactNode) {
  return renderWithIntl(<WithSession session={sessionWith([])}>{ui}</WithSession>);
}

function expectAvatarOn(surface: string): void {
  const image = screen.getByTestId(`${surface}__avatar-${HOLDER.id}__image`);
  expect(image).toHaveAttribute(
    "src",
    `/api/v1/backoffice/users/${HOLDER.id}/avatar?v=${Date.parse(HOLDER.updatedAt)}`,
  );
  expect(image).toHaveAttribute("alt", "");
  expect(screen.queryByTestId(`${surface}__avatar-${NONE.id}__image`)).toBeNull();
  expect(screen.getByTestId(`${surface}__avatar-${NONE.id}__placeholder`)).toHaveTextContent("GR");
}

describe("user avatar on the list surfaces", () => {
  it("shows it in the table email cell", () => {
    inSession(
      <UsersTable
        users={[HOLDER, NONE]}
        visible={["roles", "status"]}
        onInvitationChanged={noop}
        onInvitationActionFailed={noop}
        focusOnRevoked={{ current: null }}
      />,
    );

    expectAvatarOn("users-table");
  });

  it("shows it on the card", () => {
    inSession(
      <UsersCards
        users={[HOLDER, NONE]}
        onInvitationChanged={noop}
        onInvitationActionFailed={noop}
        focusOnRevoked={{ current: null }}
      />,
    );

    expectAvatarOn("users-cards");
  });

  it("shows it on the stacked row", () => {
    inSession(
      <UsersStackedList
        users={[HOLDER, NONE]}
        onInvitationChanged={noop}
        onInvitationActionFailed={noop}
        focusOnRevoked={{ current: null }}
      />,
    );

    expectAvatarOn("users-stacked");
  });
});
