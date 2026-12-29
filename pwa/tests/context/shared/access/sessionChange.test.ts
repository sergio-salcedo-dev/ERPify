import { globSync, readFileSync } from "node:fs";
import path from "node:path";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { ApiAcceptInvitationRepository } from "@/context/backoffice/user/infrastructure/ApiAcceptInvitationRepository";
import { ApiLoginRepository } from "@/context/backoffice/user/infrastructure/ApiLoginRepository";
import { ApiRedeemRecoverySecretRepository } from "@/context/backoffice/user/infrastructure/ApiRedeemRecoverySecretRepository";
import { ApiResetPasswordRepository } from "@/context/backoffice/user/infrastructure/ApiResetPasswordRepository";
import { ApiIdentityRepository } from "@/context/shared/access/infrastructure/ApiIdentityRepository";
import { ApiSecondFactorRepository } from "@/context/shared/access/infrastructure/ApiSecondFactorRepository";
import { ApiSessionsRepository } from "@/context/shared/access/infrastructure/ApiSessionsRepository";
import {
  oneSessionChangeAtATime,
  SESSION_CHANGE_WAIT_MS,
} from "@/context/shared/access/infrastructure/sessionChange";
import { recoveryCodesRead } from "@/context/shared/access/application/unreadRecoveryCodes";
import { SignOutWaitsForRecoveryCodes } from "@/context/shared/access/domain/SignOutWaitsForRecoveryCodes";
import {
  credentialReplacedSince,
  deferCredentialReplacementReload,
  resetCredentialReplacementForTests,
} from "@/context/shared/navigation/infrastructure/credentialReplacement";
import type { HttpClient } from "@/context/shared/http-client/domain/HttpClient";
import { API_ENDPOINTS } from "@/context/shared/http-client/infrastructure/ApiEndpoints";

const SIGN_OUT = API_ENDPOINTS.IDENTITY.SESSIONS_REVOKE_CURRENT;
const PASSWORDS = { currentPassword: "a", newPassword: "b" };
const ENABLED = { data: { enabledAt: "2026-12-01T10:00:00+00:00", recoveryCodes: ["7KQ2"] } };

/** A lock as the browser keeps it: one holder of a name at a time, and a wait that ends when its signal does. */
function exclusiveLocks() {
  const held = new Map<string, Promise<unknown>>();
  return {
    request: vi.fn(
      async (name: string, { signal }: { signal: AbortSignal }, run: () => Promise<unknown>) => {
        const before = held.get(name) ?? Promise.resolve();
        const turn = before.then(() => {
          signal.throwIfAborted();
          return run();
        });
        held.set(
          name,
          turn.catch(() => undefined),
        );
        return Promise.race([
          turn,
          new Promise((_, reject) =>
            signal.addEventListener("abort", () => reject(signal.reason), { once: true }),
          ),
        ]);
      },
    ),
  };
}

beforeEach(() => {
  resetCredentialReplacementForTests();
  localStorage.clear();
});

afterEach(() => {
  recoveryCodesRead();
  vi.useRealTimers();
  vi.unstubAllGlobals();
});

const pending = <T>() => {
  let answer!: (value: T) => void;
  const promise = new Promise<T>((resolve) => (answer = resolve));
  return { promise, answer };
};

describe("a sign-out pressed while the session is being replaced", () => {
  it.each<[string, (client: HttpClient) => Promise<unknown>]>([
    ["a password change", (c) => new ApiIdentityRepository(c).changePassword(PASSWORDS)],
    ["a second-factor confirmation", (c) => new ApiSecondFactorRepository(c).confirm("123456")],
    [
      "a password reset",
      (c) => new ApiResetPasswordRepository(c).reset({ token: "t", password: "p" }),
    ],
    [
      "an accepted invitation",
      (c) => new ApiAcceptInvitationRepository(c).accept({ token: "t", password: "p" }),
    ],
    ["a redeemed recovery secret", (c) => new ApiRedeemRecoverySecretRepository(c).redeem("s")],
    [
      "a change of organization",
      (c) =>
        new ApiSessionsRepository(c).switchOrganization({
          id: "m",
          organizationName: "Sur",
          active: false,
        }),
    ],
    ["a sign-in", (c) => new ApiLoginRepository(c).login({ email: "e", password: "p" })],
  ])("waits for %s to be answered", async (_label, replace) => {
    let answer!: () => void;
    const post = vi
      .fn()
      .mockImplementationOnce(() => new Promise<void>((resolve) => (answer = resolve)))
      .mockResolvedValue(undefined);
    const client = { post } as unknown as HttpClient;

    // What the change makes of an empty answer is its own affair.
    const replaced = replace(client).catch(() => undefined);
    await vi.waitFor(() => expect(post).toHaveBeenCalledTimes(1));
    const signedOut = new ApiSessionsRepository(client).revokeCurrent();
    await new Promise((resolve) => setTimeout(resolve, 0));
    expect(post).toHaveBeenCalledTimes(1);

    answer();
    await Promise.all([replaced, signedOut]);
    expect(post.mock.calls[1]?.[0]).toBe(SIGN_OUT);
  });
});

describe("a change of session sent while a sign-out is on its way", () => {
  it("waits for the sign-out to be answered", async () => {
    const out = pending<void>();
    const post = vi.fn().mockReturnValueOnce(out.promise).mockResolvedValue(undefined);
    const client = { post } as unknown as HttpClient;

    const signedOut = new ApiSessionsRepository(client).revokeCurrent();
    const changed = new ApiIdentityRepository(client).changePassword(PASSWORDS);
    await new Promise((resolve) => setTimeout(resolve, 0));
    expect(post.mock.calls.map(([url]) => url)).toEqual([SIGN_OUT]);

    out.answer();
    await Promise.all([signedOut, changed]);
    expect(post.mock.calls[1]?.[0]).toBe(API_ENDPOINTS.IDENTITY.CHANGE_PASSWORD);
  });
});

describe("a sign-out pressed while a second factor is confirmed", () => {
  it("sends nothing once the codes came, until they are saved", async () => {
    const confirmed = pending<typeof ENABLED>();
    const post = vi.fn().mockReturnValueOnce(confirmed.promise).mockResolvedValue(undefined);
    const sessions = new ApiSessionsRepository({ post } as unknown as HttpClient);

    const enabled = new ApiSecondFactorRepository({ post } as unknown as HttpClient).confirm("1");
    const signedOut = sessions.revokeCurrent().catch((error: unknown) => error);
    confirmed.answer(ENABLED);

    await expect(enabled).resolves.toMatchObject({ recoveryCodes: ["7KQ2"] });
    expect(await signedOut).toBeInstanceOf(SignOutWaitsForRecoveryCodes);
    expect(post).toHaveBeenCalledTimes(1);

    recoveryCodesRead();
    await sessions.revokeCurrent();
    expect(post).toHaveBeenLastCalledWith(SIGN_OUT, undefined, undefined, undefined);
  });

  it("goes on when the code was refused", async () => {
    const post = vi.fn().mockRejectedValueOnce(new Error("refused")).mockResolvedValue(undefined);
    const client = { post } as unknown as HttpClient;

    const enabled = new ApiSecondFactorRepository(client).confirm("1").catch(() => undefined);
    await Promise.all([enabled, new ApiSessionsRepository(client).revokeCurrent()]);

    expect(post).toHaveBeenCalledTimes(2);
  });
});

describe("a request refused as signed out before the change of session answers", () => {
  it.each<[string, (client: HttpClient) => Promise<unknown>, unknown]>([
    ["a password change", (c) => new ApiIdentityRepository(c).changePassword(PASSWORDS), undefined],
    ["a second factor", (c) => new ApiSecondFactorRepository(c).confirm("1"), ENABLED],
    [
      "a password reset",
      (c) => new ApiResetPasswordRepository(c).reset({ token: "t", password: "p" }),
      undefined,
    ],
  ])("waits for %s, and learns that it replaced the session", async (_label, change, body) => {
    const change_ = pending<unknown>();
    const refusedAt = Date.now();
    const wasReplaced = vi.fn(() => credentialReplacedSince(refusedAt));

    const changing = change({ post: () => change_.promise } as unknown as HttpClient);
    expect(deferCredentialReplacementReload(() => void wasReplaced())).toBe(true);
    expect(wasReplaced).not.toHaveBeenCalled();

    change_.answer(body);
    await changing;
    expect(wasReplaced).toHaveReturnedWith(true);
  });
});

/**
 * Every route whose controller changes the session of the browser, and the sign-in, which is the firewall's. It reads
 * text and counts by file: a call through another name of the endpoint is not seen, nor one beside a turn meant for
 * another call of the same file.
 */
describe("who changes the session", () => {
  const root = path.resolve(__dirname, "../../../../..");
  const read = (dir: string, glob: string): [string, string][] =>
    globSync(glob, { cwd: path.join(root, dir) }).map((file) => [
      file.split(path.sep).join("/"),
      readFileSync(path.join(root, dir, file), "utf8"),
    ]);
  const routes = read("api/src", "**/*Controller.php")
    .filter(([, source]) => /ReauthenticateDevice|SessionCookieLeavesOnPurpose/.test(source))
    .map(([, source]) => /#\[Route\('([^']+)'/.exec(source)?.[1] ?? "no route");
  const endpoints = Object.entries(API_ENDPOINTS).flatMap(([group, entries]) =>
    Object.entries(entries).flatMap(([name, value]) =>
      typeof value === "string"
        ? [[`${group}.${name}`, value]]
        : Object.entries(value as object).map(([leaf, url]) => [
            `${group}.${name}.${leaf}`,
            String(url),
          ]),
    ),
  );
  const changing = [
    "BACKOFFICE.LOGIN",
    ...routes.map((route) => endpoints.find(([, url]) => url.endsWith(route))?.[0] ?? route),
  ];

  it("sends each of them through its turn", () => {
    expect(changing).toHaveLength(8);
    expect(changing.filter((name) => name.includes("/"))).toEqual([]);

    const callers = read("pwa/src", "context/**/*Repository.ts").map(([file, source]) => ({
      file,
      calls: changing.filter((name) => source.includes(`API_ENDPOINTS.${name},`)).length,
      turns: source.split("oneSessionChangeAtATime(").length - 1,
    }));

    expect(callers.reduce((sum, { calls }) => sum + calls, 0)).toBe(changing.length);
    expect(callers.filter(({ calls, turns }) => turns < calls)).toEqual([]);
  });
});

describe("oneSessionChangeAtATime", () => {
  describe.each([
    ["a browser with locks", () => ({ locks: exclusiveLocks() })],
    ["a browser without them", () => ({})],
  ])("in %s", (_label, navigator) => {
    beforeEach(() => vi.stubGlobal("navigator", navigator()));

    it("starts the second when the first has ended", async () => {
      const first = pending<void>();
      const second = vi.fn(async () => "second");

      const running = oneSessionChangeAtATime(() => first.promise);
      const waiting = oneSessionChangeAtATime(second);
      await new Promise((resolve) => setTimeout(resolve, 0));
      expect(second).not.toHaveBeenCalled();

      first.answer();
      await running;
      await expect(waiting).resolves.toBe("second");
    });

    it("gives up its turn after a while, and then sends nothing even if the first ends", async () => {
      vi.useFakeTimers();
      const first = pending<void>();
      const post = vi.fn().mockResolvedValue(undefined);

      const running = oneSessionChangeAtATime(() => first.promise);
      const signedOut = new ApiSessionsRepository({ post } as unknown as HttpClient)
        .revokeCurrent()
        .catch((error: unknown) => error);
      await vi.advanceTimersByTimeAsync(SESSION_CHANGE_WAIT_MS);

      expect(await signedOut).toMatchObject({
        problem: { type: "session-change-busy", status: 0 },
      });
      first.answer();
      await running;
      await vi.advanceTimersByTimeAsync(0);
      expect(post).not.toHaveBeenCalled();
    });

    it("lets the one that has its turn take as long as it takes", async () => {
      vi.useFakeTimers();
      const change = pending<string>();
      const running = oneSessionChangeAtATime(() => change.promise);

      await vi.advanceTimersByTimeAsync(SESSION_CHANGE_WAIT_MS * 2);
      change.answer("done");

      await expect(running).resolves.toBe("done");
    });
  });

  it("asks for one lock, whatever the change: two names would be two queues", async () => {
    const locks = exclusiveLocks();
    vi.stubGlobal("navigator", { locks });

    await oneSessionChangeAtATime(async () => "first");
    await oneSessionChangeAtATime(async () => "second");

    expect(new Set(locks.request.mock.calls.map(([name]) => name)).size).toBe(1);
  });

  it("goes on after a change that failed, which reports to its own caller", async () => {
    vi.stubGlobal("navigator", {});
    const failed = oneSessionChangeAtATime(async () => {
      throw new Error("refused");
    });
    const next = oneSessionChangeAtATime(async () => "next");

    await expect(failed).rejects.toThrow("refused");
    await expect(next).resolves.toBe("next");
  });
});
