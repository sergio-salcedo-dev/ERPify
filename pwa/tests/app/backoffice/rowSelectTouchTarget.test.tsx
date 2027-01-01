import type { ReactElement } from "react";
import { expect, it, vi } from "vitest";
import { screen } from "@testing-library/react";
import { renderWithIntl } from "../../_intl";
import { BankAccountsCards } from "@/app/backoffice/bank-accounts/_components/BankAccountsCards";
import { BankAccountsStackedList } from "@/app/backoffice/bank-accounts/_components/BankAccountsStackedList";
import { BanksCards } from "@/app/backoffice/banks/_components/BanksCards";
import { BanksStackedList } from "@/app/backoffice/banks/_components/BanksStackedList";
import { UsersCards } from "@/app/backoffice/users/_components/UsersCards";
import { UsersStackedList } from "@/app/backoffice/users/_components/UsersStackedList";
import { User } from "@/context/backoffice/user/domain/User";
import { Role } from "@/context/shared/access/domain/Role";
import { UserStatus } from "@/context/shared/access/domain/UserStatus";
import { ACME_CHECKING } from "./bank-accounts/_fixtures";
import { ACME } from "./banks/_fixtures";
import { WithSession, sessionWith } from "./banks/_session";

vi.mock("next/navigation", () => ({
  useRouter: () => ({ push: vi.fn(), refresh: vi.fn(), back: vi.fn() }),
  usePathname: () => "/backoffice",
}));

const ADA = new User(
  "0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a5c",
  "ada@erpify.test",
  UserStatus.ACTIVE,
  [Role.VIEWER],
  "2026-07-01T10:00:00+00:00",
  "2026-07-02T11:00:00+00:00",
);

const noop = () => undefined;
const selection = { selectedIds: new Set<string>(), onToggleSelect: noop };
const users = {
  ...selection,
  users: [ADA],
  onInvitationChanged: noop,
  onInvitationActionFailed: noop,
  focusOnRevoked: { current: null },
};
const banks = { ...selection, banks: [ACME], onBankDeleteFailed: noop };
const accounts = { ...selection, accounts: [ACME_CHECKING], onAccountDeleteFailed: noop };

// The area is an overlay of the row: without a place above the link that covers the row, a tap beside the box opens
// the record instead of selecting it.
it.each<[string, ReactElement, string]>([
  ["bank cards", <BanksCards key="a" {...banks} />, `banks-cards__select-${ACME.id}`],
  ["stacked banks", <BanksStackedList key="b" {...banks} />, `banks-stacked__select-${ACME.id}`],
  [
    "account cards",
    <BankAccountsCards key="c" {...accounts} />,
    `bank-accounts-cards__select-${ACME_CHECKING.id}`,
  ],
  [
    "stacked accounts",
    <BankAccountsStackedList key="d" {...accounts} />,
    `bank-accounts-stacked__select-${ACME_CHECKING.id}`,
  ],
  ["user cards", <UsersCards key="e" {...users} />, `users-cards__select-${ADA.id}`],
  ["stacked users", <UsersStackedList key="f" {...users} />, `users-stacked__select-${ADA.id}`],
])("the checkbox of %s has a 44px touch area above the link of the row", (_what, list, box) => {
  renderWithIntl(<WithSession session={sessionWith([])}>{list}</WithSession>);

  expect(screen.getByTestId(box).closest("label")).toHaveClass(
    "touch-target",
    "any-pointer-coarse:size-11",
    "relative",
    "z-10",
  );
});
