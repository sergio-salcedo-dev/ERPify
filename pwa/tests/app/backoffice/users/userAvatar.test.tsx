import { describe, expect, it } from "vitest";
import { fireEvent, screen } from "@testing-library/react";
import { renderWithIntl } from "../../../_intl";
import { UserAvatar } from "@/app/backoffice/_components/UserAvatar";
import { User } from "@/context/backoffice/user/domain/User";
import { Role } from "@/context/shared/access/domain/Role";
import { UserStatus } from "@/context/shared/access/domain/UserStatus";

/**
 * The read-only avatar of the user surfaces: the owner-scoped image when the row says one is held,
 * the initials monogram otherwise — and no request at all for a user who holds none.
 */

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

const HOLDER = user("0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a5c", "ada.lovelace@erpify.test", true);
const NONE = user("0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a5d", "grace@erpify.test", false);

describe("UserAvatar", () => {
  it("reads a held avatar from the owner route, decoratively (the email is beside it)", () => {
    renderWithIntl(<UserAvatar user={HOLDER} testId="a" />);

    const image = screen.getByTestId("a__image");
    expect(image).toHaveAttribute(
      "src",
      `/api/v1/backoffice/users/${HOLDER.id}/avatar?v=${Date.parse(HOLDER.updatedAt)}`,
    );
    expect(image).toHaveAttribute("alt", "");
  });

  it("shows the initials of the email's local part and requests nothing when none is held", () => {
    renderWithIntl(<UserAvatar user={NONE} testId="a" />);

    expect(screen.queryByTestId("a__image")).not.toBeInTheDocument();
    expect(screen.getByTestId("a__placeholder")).toHaveTextContent("GR");
  });

  it("falls back to the monogram when the held avatar cannot be read", () => {
    renderWithIntl(<UserAvatar user={HOLDER} testId="a" />);

    fireEvent.error(screen.getByTestId("a__image"));

    expect(screen.queryByTestId("a__image")).not.toBeInTheDocument();
    expect(screen.getByTestId("a__placeholder")).toHaveTextContent("AD");
  });

  it("loads a new URL once the user changes, so a failed or replaced avatar is tried again", () => {
    const { rerender } = renderWithIntl(<UserAvatar user={HOLDER} testId="a" />);
    fireEvent.error(screen.getByTestId("a__image"));
    expect(screen.queryByTestId("a__image")).not.toBeInTheDocument();

    const changed = new User(
      HOLDER.id,
      HOLDER.email,
      HOLDER.status,
      HOLDER.roles,
      HOLDER.createdAt,
      "2026-07-03T09:00:00+00:00",
      true,
    );
    rerender(<UserAvatar user={changed} testId="a" />);

    expect(screen.getByTestId("a__image")).toHaveAttribute(
      "src",
      `/api/v1/backoffice/users/${HOLDER.id}/avatar?v=${Date.parse("2026-07-03T09:00:00+00:00")}`,
    );
  });
});
