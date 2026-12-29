import { beforeEach, describe, expect, it, vi } from "vitest";
import { fireEvent, screen } from "@testing-library/react";
import { Locale } from "@/context/shared/i18n/domain/Locale";
import { renderWithIntl } from "../../../_intl";

const run = vi.hoisted(() => vi.fn());
const me = vi.hoisted(() => vi.fn());
const push = vi.hoisted(() => vi.fn());
const error = vi.hoisted(() => vi.fn());

vi.mock("@/context/shared/dependency-injection/infrastructure/Container", () => ({
  container: {
    get: (token: string) =>
      ["BackOfficeRemoveUserFromOrganization", "BackOfficeFulfilIdentityErasure"].includes(token)
        ? { run }
        : { me },
  },
}));

vi.mock("@/context/shared/notification/infrastructure/Toast", () => ({
  toastNotifier: { success: vi.fn(), error, info: vi.fn(), warning: vi.fn(), dismissAll: vi.fn() },
}));

vi.mock("next/navigation", () => ({
  useRouter: () => ({ push }),
  usePathname: () => "/backoffice/users",
}));

import { UserEraseControl } from "@/app/backoffice/users/_components/UserEraseControl";
import { UserRemoveControl } from "@/app/backoffice/users/_components/UserRemoveControl";
import { AuthProvider } from "@/context/shared/access/infrastructure/ui/AuthProvider";
import { User } from "@/context/backoffice/user/domain/User";
import { UserStatus } from "@/context/shared/access/domain/UserStatus";
import { Permission } from "@/context/shared/access/domain/Permission";
import { Role } from "@/context/shared/access/domain/Role";
import { HttpError } from "@/context/shared/http-client/domain/HttpError";
import { NETWORK_ERROR, REQUEST_TIMEOUT } from "@/context/shared/http-client/domain/HttpClient";

const EMAIL = "mallory@erpify.test";

function person(status: UserStatus): User {
  return User.fromPrimitives({
    id: "0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a5c",
    email: EMAIL,
    status,
    roles: [Role.VIEWER],
    createdAt: "2026-01-01T00:00:00+00:00",
    updatedAt: "2026-01-02T00:00:00+00:00",
  });
}

const TARGET = person(UserStatus.ACTIVE);
const PENDING = person(UserStatus.INVITED);

const CONTROLS = { erase: UserEraseControl, remove: UserRemoveControl } as const;

const ACTS = (["erase", "remove"] as const).flatMap((act) =>
  [Locale.EN, Locale.ES].map((locale) => ({ act, locale })),
);

const UNKNOWN = {
  erase: {
    [Locale.EN]: ["It is not known whether the user was erased", "Back to users"],
    [Locale.ES]: ["No se sabe si el usuario se ha suprimido", "Volver a usuarios"],
  },
  remove: {
    [Locale.EN]: ["It is not known whether the user was removed", "Back to users"],
    [Locale.ES]: ["No se sabe si el usuario se ha quitado de la organización", "Volver a usuarios"],
  },
} as const;

function offer(act: "erase" | "remove", locale: Locale, user: User = TARGET) {
  const Control = CONTROLS[act];
  return renderWithIntl(
    <AuthProvider>
      <Control user={user} />
    </AuthProvider>,
    locale,
  );
}

async function perform(act: "erase" | "remove"): Promise<void> {
  fireEvent.click(await screen.findByTestId(`user-${act}__trigger`));
  fireEvent.change(await screen.findByTestId(`user-${act}__confirm-input`), {
    target: { value: EMAIL },
  });
  fireEvent.click(screen.getByTestId(`user-${act}__confirm`));
  fireEvent.change(await screen.findByTestId(`user-${act}-proof__password`), {
    target: { value: "callerPassword1" },
  });
  fireEvent.click(screen.getByTestId(`user-${act}-proof__confirm`));
}

function unanswered(type: string): HttpError {
  return new HttpError({
    type,
    title: "No answer",
    status: 0,
    instance: "0190ffff-aaaa-7bbb-8ccc-0d1e2f3a4b60",
    "correlation-id": "0190ffff-aaaa-7bbb-8ccc-0d1e2f3a4b61",
  });
}

describe("an irreversible act on a person", () => {
  beforeEach(() => {
    vi.clearAllMocks();
    me.mockResolvedValue({
      id: "0190ffff-aaaa-7bbb-8ccc-0d1e2f3a4b5c",
      email: "admin@erpify.test",
      status: UserStatus.ACTIVE,
      roles: [Role.ADMIN],
      permissions: [Permission.USERS_READ, Permission.USERS_ERASE],
    });
  });

  it.each(
    ACTS.flatMap((each) => [NETWORK_ERROR, REQUEST_TIMEOUT].map((type) => ({ ...each, type }))),
  )(
    "is not called a failure when no answer arrived: $act, $locale, $type",
    async ({ act, locale, type }) => {
      run.mockRejectedValueOnce(unanswered(type));
      offer(act, locale);

      await perform(act);

      const [unknown, back] = UNKNOWN[act][locale];
      expect(await screen.findByTestId(`user-${act}__error`)).toHaveTextContent(unknown);
      expect(error).toHaveBeenCalledWith(unknown);
      const link = screen.getByTestId(`user-${act}__back`);
      expect(link).toHaveTextContent(back);
      expect(link).toHaveAttribute("href", "/backoffice/users");
      expect(push).not.toHaveBeenCalled();
    },
  );

  it.each([
    [Locale.EN, "It is not known whether the invitation was erased"],
    [Locale.ES, "No se sabe si la invitación se ha suprimido"],
  ])("speaks of the invitation when the row is pending: %s", async (locale, unknown) => {
    run.mockRejectedValueOnce(unanswered(NETWORK_ERROR));
    offer("erase", locale, PENDING);

    await perform("erase");

    expect(await screen.findByTestId("user-erase__error")).toHaveTextContent(unknown);
    expect(error).toHaveBeenCalledWith(unknown);
  });

  it.each(ACTS)("is asked for by the words it shows: $act, $locale", async ({ act, locale }) => {
    offer(act, locale);

    const trigger = await screen.findByTestId(`user-${act}__trigger`);

    expect(trigger.getAttribute("aria-label")).toContain(trigger.textContent);
  });

  it.each(["erase", "remove"] as const)(
    "is refused in the API's words, with no way back offered: %s",
    async (act) => {
      run.mockRejectedValueOnce(unanswered("last-active-administrator-protected"));
      offer(act, Locale.EN);

      await perform(act);

      expect(await screen.findByTestId(`user-${act}__error`)).toHaveTextContent("No answer");
      expect(screen.queryByTestId(`user-${act}__back`)).not.toBeInTheDocument();
    },
  );

  it.each(["erase", "remove"] as const)(
    "forgets the retyped email when the dialog closes, and the refusal when it is dismissed: %s",
    async (act) => {
      run.mockRejectedValueOnce(unanswered("last-active-administrator-protected"));
      offer(act, Locale.EN);

      fireEvent.click(await screen.findByTestId(`user-${act}__trigger`));
      fireEvent.change(await screen.findByTestId(`user-${act}__confirm-input`), {
        target: { value: EMAIL },
      });
      fireEvent.click(screen.getByTestId(`user-${act}__cancel`));

      await perform(act);
      fireEvent.click(await screen.findByTestId(`user-${act}__error__dismiss`));
      expect(screen.queryByTestId(`user-${act}__error`)).not.toBeInTheDocument();

      fireEvent.click(await screen.findByTestId(`user-${act}__trigger`));
      expect(await screen.findByTestId(`user-${act}__confirm-input`)).toHaveValue("");
    },
  );
});
