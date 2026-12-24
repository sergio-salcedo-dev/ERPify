import { beforeEach, describe, expect, it, vi } from "vitest";
import {
  ThemePreferenceSync,
  ThemeSaveState,
} from "@/context/shared/preferences/application/ThemePreferenceSync";
import type { UserPreferences } from "@/context/shared/preferences/domain/UserPreferences";
import { Theme } from "@/context/shared/theme/domain/Theme";

interface Deferred<T> {
  promise: Promise<T>;
  resolve: (value: T) => void;
  reject: (reason: unknown) => void;
}

function deferred<T>(): Deferred<T> {
  let resolve!: (value: T) => void;
  let reject!: (reason: unknown) => void;
  const promise = new Promise<T>((res, rej) => {
    resolve = res;
    reject = rej;
  });
  return { promise, resolve, reject };
}

const read = vi.fn<() => Promise<UserPreferences>>();
const replace = vi.fn<(preferences: UserPreferences) => Promise<UserPreferences>>();
const applyTheme = vi.fn<(theme: Theme) => void>();
const onState = vi.fn<(state: ThemeSaveState) => void>();
const onSaveFailure = vi.fn<(error: unknown) => void>();
const onReadFailure = vi.fn<(error: unknown) => void>();

function sync(): ThemePreferenceSync {
  const subject = new ThemePreferenceSync({
    repository: () => ({ read, replace }),
    onState,
    onSaveFailure,
    onReadFailure,
  });
  subject.applyWith(applyTheme);
  return subject;
}

async function signedIn(stored: Theme = Theme.LIGHT): Promise<ThemePreferenceSync> {
  read.mockResolvedValueOnce({ theme: stored });
  const subject = sync();
  await subject.start();
  applyTheme.mockClear();
  onState.mockClear();
  return subject;
}

beforeEach(() => {
  vi.resetAllMocks();
});

describe("ThemePreferenceSync", () => {
  describe("with nobody signed in", () => {
    it("applies a choice on the device and asks the server nothing", async () => {
      await sync().choose(Theme.DARK, Theme.SYSTEM);

      expect(applyTheme).toHaveBeenCalledExactlyOnceWith(Theme.DARK);
      expect(read).not.toHaveBeenCalled();
      expect(replace).not.toHaveBeenCalled();
      expect(onState).not.toHaveBeenCalled();
    });
  });

  it("applies through the setter it was last handed", async () => {
    const replaced = vi.fn<(theme: Theme) => void>();
    const subject = sync();

    subject.applyWith(replaced);
    await subject.choose(Theme.DARK, Theme.SYSTEM);

    expect(replaced).toHaveBeenCalledExactlyOnceWith(Theme.DARK);
    expect(applyTheme).not.toHaveBeenCalled();
  });

  describe("when a person signs in", () => {
    it("applies the theme the server holds for them", async () => {
      read.mockResolvedValue({ theme: Theme.DARK });

      await sync().start();

      expect(applyTheme).toHaveBeenCalledExactlyOnceWith(Theme.DARK);
    });

    it("keeps the theme of the device when the server cannot be read", async () => {
      const failure = new Error("unreachable");
      read.mockRejectedValue(failure);

      await sync().start();

      expect(applyTheme).not.toHaveBeenCalled();
      expect(onReadFailure).toHaveBeenCalledExactlyOnceWith(failure);
    });

    it("does not let a slow read undo a choice made while it was in flight", async () => {
      const slowRead = deferred<UserPreferences>();
      read.mockReturnValue(slowRead.promise);
      replace.mockResolvedValue({ theme: Theme.DARK });
      const subject = sync();

      const started = subject.start();
      const chosen = subject.choose(Theme.DARK, Theme.SYSTEM);
      slowRead.resolve({ theme: Theme.LIGHT });
      await Promise.all([started, chosen]);

      expect(applyTheme.mock.calls).toEqual([[Theme.DARK]]);
    });

    it("drops the answer meant for a person who has signed out since", async () => {
      const slowRead = deferred<UserPreferences>();
      read.mockReturnValue(slowRead.promise);
      const subject = sync();

      const started = subject.start();
      subject.stop();
      slowRead.resolve({ theme: Theme.DARK });
      await started;

      expect(applyTheme).not.toHaveBeenCalled();
    });
  });

  describe("when a signed-in person chooses a theme", () => {
    it("applies it before the server answers, then reports it saved", async () => {
      const subject = await signedIn();
      const slowWrite = deferred<UserPreferences>();
      replace.mockReturnValue(slowWrite.promise);

      const chosen = subject.choose(Theme.DARK, Theme.LIGHT);

      expect(applyTheme).toHaveBeenCalledExactlyOnceWith(Theme.DARK);
      expect(onState).toHaveBeenLastCalledWith(ThemeSaveState.SAVING);

      slowWrite.resolve({ theme: Theme.DARK });
      await chosen;

      expect(replace).toHaveBeenCalledExactlyOnceWith({ theme: Theme.DARK });
      expect(onState).toHaveBeenLastCalledWith(ThemeSaveState.SAVED);
      expect(applyTheme).toHaveBeenCalledTimes(1);
    });

    it("restores the theme the server holds when the write fails, and says so", async () => {
      const subject = await signedIn(Theme.LIGHT);
      const failure = new Error("refused");
      replace.mockRejectedValue(failure);

      await subject.choose(Theme.DARK, Theme.LIGHT);

      expect(applyTheme.mock.calls).toEqual([[Theme.DARK], [Theme.LIGHT]]);
      expect(onState).toHaveBeenLastCalledWith(ThemeSaveState.FAILED);
      expect(onSaveFailure).toHaveBeenCalledExactlyOnceWith(failure);
    });

    it("restores the last theme that was saved, not the one the session started with", async () => {
      const subject = await signedIn(Theme.LIGHT);
      replace.mockResolvedValueOnce({ theme: Theme.DARK });
      await subject.choose(Theme.DARK, Theme.LIGHT);
      applyTheme.mockClear();
      replace.mockRejectedValueOnce(new Error("refused"));

      await subject.choose(Theme.SYSTEM, Theme.DARK);

      expect(applyTheme.mock.calls).toEqual([[Theme.SYSTEM], [Theme.DARK]]);
    });

    it("falls back to the theme shown before the choice when the server never answered", async () => {
      read.mockRejectedValue(new Error("unreachable"));
      const subject = sync();
      await subject.start();
      replace.mockRejectedValue(new Error("refused"));

      await subject.choose(Theme.DARK, Theme.SYSTEM);

      expect(applyTheme.mock.calls).toEqual([[Theme.DARK], [Theme.SYSTEM]]);
    });

    it("sends only the last of several quick choices, after the write in flight", async () => {
      const subject = await signedIn(Theme.LIGHT);
      const first = deferred<UserPreferences>();
      replace.mockReturnValueOnce(first.promise).mockResolvedValueOnce({ theme: Theme.LIGHT });

      const one = subject.choose(Theme.DARK, Theme.LIGHT);
      await Promise.resolve();
      const two = subject.choose(Theme.SYSTEM, Theme.DARK);
      const three = subject.choose(Theme.LIGHT, Theme.SYSTEM);
      first.resolve({ theme: Theme.DARK });
      await Promise.all([one, two, three]);

      expect(replace.mock.calls).toEqual([[{ theme: Theme.DARK }], [{ theme: Theme.LIGHT }]]);
      expect(onState).toHaveBeenLastCalledWith(ThemeSaveState.SAVED);
    });

    it("leaves a failed write to the later choice that replaced it", async () => {
      const subject = await signedIn(Theme.LIGHT);
      const first = deferred<UserPreferences>();
      replace.mockReturnValueOnce(first.promise).mockResolvedValueOnce({ theme: Theme.SYSTEM });

      const one = subject.choose(Theme.DARK, Theme.LIGHT);
      await Promise.resolve();
      const two = subject.choose(Theme.SYSTEM, Theme.DARK);
      first.reject(new Error("refused"));
      await Promise.all([one, two]);

      expect(applyTheme.mock.calls).toEqual([[Theme.DARK], [Theme.SYSTEM]]);
      expect(onSaveFailure).not.toHaveBeenCalled();
      expect(onState).toHaveBeenLastCalledWith(ThemeSaveState.SAVED);
    });
  });

  describe("after the person signs out", () => {
    it("asks the server nothing more and reports no pending save", async () => {
      const subject = await signedIn();

      subject.stop();
      await subject.choose(Theme.DARK, Theme.LIGHT);

      expect(onState.mock.calls).toEqual([[ThemeSaveState.IDLE]]);
      expect(replace).not.toHaveBeenCalled();
      expect(applyTheme).toHaveBeenCalledExactlyOnceWith(Theme.DARK);
    });

    it("does not undo the device theme for a write that fails afterwards", async () => {
      const subject = await signedIn(Theme.LIGHT);
      const slowWrite = deferred<UserPreferences>();
      replace.mockReturnValue(slowWrite.promise);

      const chosen = subject.choose(Theme.DARK, Theme.LIGHT);
      await Promise.resolve();
      subject.stop();
      slowWrite.reject(new Error("session ended"));
      await chosen;

      expect(applyTheme.mock.calls).toEqual([[Theme.DARK]]);
      expect(onSaveFailure).not.toHaveBeenCalled();
    });
  });
});
