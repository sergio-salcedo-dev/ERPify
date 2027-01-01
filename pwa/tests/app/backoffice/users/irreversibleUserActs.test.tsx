import { beforeEach, describe, expect, it, vi } from "vitest";
import { fireEvent, screen, waitFor } from "@testing-library/react";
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

/** What tells apart whoever is still listed because it did not happen from whoever is only listed for now. */
const STILL_THERE = {
  [Locale.EN]: "it may not have finished: wait a minute and look again before repeating it",
  [Locale.ES]: "puede que no haya terminado: espera un minuto y vuelve a mirar antes de repetirlo",
} as const;

function unanswered(type: string, status = 0): HttpError {
  return new HttpError({
    type,
    title: "No answer",
    status,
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

  it.each(["erase", "remove"] as const)(
    "is not offered again once done, while the list is on its way: %s",
    async (act) => {
      run.mockResolvedValueOnce(undefined);
      offer(act, Locale.EN);

      await perform(act);

      await waitFor(() => expect(push).toHaveBeenCalled());
      await waitFor(() => expect(screen.getByTestId(`user-${act}__trigger`)).toBeDisabled());
    },
  );

  it.each(
    ACTS.flatMap((each) =>
      (
        [
          [NETWORK_ERROR, 0],
          [REQUEST_TIMEOUT, 0],
          ["about:blank", 502],
        ] as const
      ).map(([type, status]) => ({ ...each, type, status })),
    ),
  )(
    "is not called a failure when nothing says how it ended: $act, $locale, $type",
    async ({ act, locale, type, status }) => {
      run.mockRejectedValueOnce(unanswered(type, status));
      offer(act, locale);

      await perform(act);

      const [unknown, back] = UNKNOWN[act][locale];
      expect(await screen.findByTestId(`user-${act}__error`)).toHaveTextContent(unknown);
      expect(screen.getByTestId(`user-${act}__error`)).toHaveTextContent(STILL_THERE[locale]);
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
    expect(screen.getByTestId("user-erase__error")).toHaveTextContent(STILL_THERE[locale]);
    expect(error).toHaveBeenCalledWith(unknown);
  });

  it.each([
    ["erase", "erasure-timed-out"],
    ["remove", "removal-timed-out"],
  ] as const)(
    "is a failure when the server says so, however it failed: %s",
    async (act, timedOut) => {
      run.mockRejectedValueOnce(unanswered(timedOut, 503));
      offer(act, Locale.EN);

      await perform(act);

      expect(await screen.findByTestId(`user-${act}__error`)).not.toHaveTextContent("not known");
      expect(screen.queryByTestId(`user-${act}__back`)).toBeNull();
    },
  );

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
