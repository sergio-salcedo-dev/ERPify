import { beforeEach, describe, expect, it, vi } from "vitest";
import {
  ThemePreferenceSync,
  ThemeSaveState,
} from "@/context/shared/preferences/application/ThemePreferenceSync";
import type {
  PreferenceChoice,
  UserPreferences,
} from "@/context/shared/preferences/domain/UserPreferences";
import type { UnclaimedChoice } from "@/context/shared/preferences/domain/UnclaimedChoice";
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
const save = vi.fn<(choice: PreferenceChoice) => Promise<void>>();
/** What the server answers, for a person who never chose a language. */
function stored(theme: Theme | null): UserPreferences {
  return { theme, language: null };
}

const applyTheme = vi.fn<(theme: Theme) => void>();
const onState = vi.fn<(state: ThemeSaveState) => void>();
const onSaveFailure = vi.fn<(error: unknown) => void>();
const onAdoptionFailure = vi.fn<(error: unknown) => void>();

/** Whether this browser shows a theme somebody chose with nobody signed in. */
class Browser implements UnclaimedChoice {
  constructor(public unclaimed = false) {}
  isUnclaimed = () => this.unclaimed;
  markUnclaimed = () => {
    this.unclaimed = true;
  };
  claim = () => {
    this.unclaimed = false;
  };
}

function sync(device: UnclaimedChoice = new Browser()): ThemePreferenceSync {
  const subject = new ThemePreferenceSync({
    repository: () => ({ read, save }),
    device,
    onState,
    onAdoptionFailure,
  });
  subject.applyWith(applyTheme);
  subject.reportSaveFailureWith(onSaveFailure);
  return subject;
}

async function signedIn(held: Theme = Theme.LIGHT): Promise<ThemePreferenceSync> {
  read.mockResolvedValueOnce(stored(held));
  const subject = sync();
  await subject.start(Theme.SYSTEM, read());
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
      expect(save).not.toHaveBeenCalled();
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
      read.mockResolvedValue(stored(Theme.DARK));

      await sync().start(Theme.SYSTEM, read());

      expect(applyTheme).toHaveBeenCalledExactlyOnceWith(Theme.DARK);
    });

    it("keeps the theme of the device when the server cannot be read", async () => {
      read.mockRejectedValue(new Error("unreachable"));

      await sync().start(Theme.SYSTEM, read());

      expect(applyTheme).not.toHaveBeenCalled();
      expect(save).not.toHaveBeenCalled();
    });

    it("does not let a slow read undo a choice made while it was in flight", async () => {
      const slowRead = deferred<UserPreferences>();
      read.mockReturnValue(slowRead.promise);
      save.mockResolvedValue(undefined);
      const subject = sync();

      const started = subject.start(Theme.SYSTEM, read());
      const chosen = subject.choose(Theme.DARK, Theme.SYSTEM);
      slowRead.resolve(stored(Theme.LIGHT));
      await Promise.all([started, chosen]);

      expect(applyTheme.mock.calls).toEqual([[Theme.DARK]]);
    });

    it("drops the answer meant for a person who has signed out since", async () => {
      const slowRead = deferred<UserPreferences>();
      read.mockReturnValue(slowRead.promise);
      const subject = sync();

      const started = subject.start(Theme.SYSTEM, read());
      subject.stop();
      slowRead.resolve(stored(Theme.DARK));
      await started;

      expect(applyTheme).not.toHaveBeenCalled();
    });
  });

  describe("when the person who signs in never chose a theme", () => {
    it("keeps the theme of the device and stores it once, so the account adopts it", async () => {
      read.mockResolvedValue(stored(null));
      save.mockResolvedValue(undefined);

      await sync(new Browser(true)).start(Theme.DARK, read());

      expect(save).toHaveBeenCalledExactlyOnceWith({ theme: Theme.DARK });
      // Nothing is applied by the sign-in: the device already shows its own theme.
      expect(applyTheme).not.toHaveBeenCalled();
      expect(onSaveFailure).not.toHaveBeenCalled();
    });

    it("does not inherit the theme another account left on the browser", async () => {
      read.mockResolvedValueOnce(stored(Theme.DARK)).mockResolvedValueOnce(stored(null));
      const browser = new Browser(true);
      const first = sync(browser);
      await first.start(Theme.LIGHT, read());
      first.stop();

      await sync(browser).start(Theme.DARK, read());

      expect(save).not.toHaveBeenCalled();
    });

    it.each<[string, (subject: ThemePreferenceSync) => Promise<void>]>([
      [
        "picked on the page, refused at sign-in",
        async (subject) => {
          await subject.choose(Theme.DARK, Theme.SYSTEM);
          save.mockRejectedValueOnce(new Error("refused"));
          await subject.start(Theme.DARK, Promise.resolve(stored(null)));
        },
      ],
      [
        "chosen signed in, still being stored at sign-out",
        async (subject) => {
          await subject.start(Theme.SYSTEM, Promise.reject(new Error("unreachable")));
          save.mockReturnValueOnce(new Promise(() => undefined));
          void subject.choose(Theme.DARK, Theme.SYSTEM);
          await Promise.resolve();
        },
      ],
    ])("never stores the theme of one person for the next: %s", async (_case, firstPerson) => {
      const browser = new Browser(true);
      const subject = sync(browser);
      await firstPerson(subject);
      subject.stop();
      save.mockClear();

      await sync(browser).start(Theme.DARK, Promise.resolve(stored(null)));

      expect(save).not.toHaveBeenCalled();
    });

    it("stores an explicit light choice of the device as well", async () => {
      read.mockResolvedValue(stored(null));
      save.mockResolvedValue(undefined);

      await sync(new Browser(true)).start(Theme.LIGHT, read());

      expect(save).toHaveBeenCalledExactlyOnceWith({ theme: Theme.LIGHT });
      expect(applyTheme).not.toHaveBeenCalled();
    });

    it("stores nothing for a device that follows the system, which is what nothing stored means", async () => {
      read.mockResolvedValue(stored(null));

      await sync(new Browser(true)).start(Theme.SYSTEM, read());

      expect(save).not.toHaveBeenCalled();
      expect(applyTheme).not.toHaveBeenCalled();
    });

    it("treats the adopted theme as the one to restore when a later choice is refused", async () => {
      read.mockResolvedValue(stored(null));
      save.mockResolvedValueOnce(undefined).mockRejectedValueOnce(new Error("refused"));
      const subject = sync(new Browser(true));
      await subject.start(Theme.DARK, read());

      await subject.choose(Theme.LIGHT, Theme.DARK);

      expect(applyTheme.mock.calls).toEqual([[Theme.LIGHT], [Theme.DARK]]);
    });

    it("stays quiet and changes nothing on the device when the adoption cannot be stored", async () => {
      const failure = new Error("unreachable");
      read.mockResolvedValue(stored(null));
      save.mockRejectedValue(failure);

      await sync(new Browser(true)).start(Theme.DARK, read());

      expect(applyTheme).not.toHaveBeenCalled();
      expect(onSaveFailure).not.toHaveBeenCalled();
      expect(onState).not.toHaveBeenCalledWith(ThemeSaveState.FAILED);
      expect(onAdoptionFailure).toHaveBeenCalledExactlyOnceWith(failure);
    });

    it("does not adopt the device theme over a choice made while the read was in flight", async () => {
      const slowRead = deferred<UserPreferences>();
      read.mockReturnValue(slowRead.promise);
      save.mockResolvedValue(undefined);
      const subject = sync(new Browser(true));

      const started = subject.start(Theme.DARK, read());
      const chosen = subject.choose(Theme.LIGHT, Theme.DARK);
      slowRead.resolve(stored(null));
      await Promise.all([started, chosen]);

      expect(save.mock.calls).toEqual([[{ theme: Theme.LIGHT }]]);
    });
  });

  describe("when a choice was made before the session arrived", () => {
    it("stores that choice once the person is known, and the stored theme does not undo it", async () => {
      read.mockResolvedValue(stored(Theme.LIGHT));
      save.mockResolvedValue(undefined);
      const subject = sync();

      await subject.choose(Theme.DARK, Theme.SYSTEM);
      expect(save).not.toHaveBeenCalled();
      await subject.start(Theme.DARK, read());

      expect(save).toHaveBeenCalledExactlyOnceWith({ theme: Theme.DARK });
      expect(applyTheme).not.toHaveBeenCalledWith(Theme.LIGHT);
    });

    it("lets a theme chosen later in another tab win over the one picked on this page", async () => {
      read.mockResolvedValue(stored(Theme.LIGHT));
      const subject = sync();
      await subject.choose(Theme.DARK, Theme.SYSTEM);

      // The library follows the other tab, so this one shows light by now.
      await subject.start(Theme.LIGHT, read());

      expect(save).not.toHaveBeenCalled();
      expect(applyTheme).toHaveBeenLastCalledWith(Theme.LIGHT);
    });

    it("stores only the last of the choices made before the session arrived", async () => {
      read.mockResolvedValue(stored(Theme.LIGHT));
      save.mockResolvedValue(undefined);
      const subject = sync();

      await subject.choose(Theme.DARK, Theme.LIGHT);
      await subject.choose(Theme.SYSTEM, Theme.DARK);
      await subject.start(Theme.SYSTEM, read());

      expect(save).toHaveBeenCalledExactlyOnceWith({ theme: Theme.SYSTEM });
    });
  });

  describe("when a signed-in person chooses a theme", () => {
    it("does not let a slow read replace what a newer write was acknowledged with", async () => {
      const slowRead = deferred<UserPreferences>();
      read.mockReturnValue(slowRead.promise);
      save.mockResolvedValueOnce(undefined).mockRejectedValueOnce(new Error("refused"));
      const subject = sync();

      const started = subject.start(Theme.SYSTEM, read());
      await subject.choose(Theme.DARK, Theme.SYSTEM);
      slowRead.resolve(stored(Theme.LIGHT));
      await started;
      applyTheme.mockClear();
      await subject.choose(Theme.SYSTEM, Theme.DARK);

      // Dark is what the server last acknowledged; light is what an older read saw.
      expect(applyTheme.mock.calls).toEqual([[Theme.SYSTEM], [Theme.DARK]]);
    });

    it("restores the theme shown before the first refused choice, never a refused one", async () => {
      read.mockRejectedValue(new Error("unreachable"));
      const subject = sync();
      await subject.start(Theme.SYSTEM, read());
      const first = deferred<void>();
      save.mockReturnValueOnce(first.promise).mockRejectedValueOnce(new Error("refused"));

      const one = subject.choose(Theme.DARK, Theme.SYSTEM);
      await Promise.resolve();
      const two = subject.choose(Theme.LIGHT, Theme.DARK);
      first.reject(new Error("refused"));
      await Promise.all([one, two]);

      expect(applyTheme.mock.calls).toEqual([[Theme.DARK], [Theme.LIGHT], [Theme.SYSTEM]]);
    });

    it("applies it before the server answers, then reports it saved", async () => {
      const subject = await signedIn();
      const slowWrite = deferred<void>();
      save.mockReturnValue(slowWrite.promise);

      const chosen = subject.choose(Theme.DARK, Theme.LIGHT);

      expect(applyTheme).toHaveBeenCalledExactlyOnceWith(Theme.DARK);
      expect(onState).toHaveBeenLastCalledWith(ThemeSaveState.SAVING);

      slowWrite.resolve();
      await chosen;

      expect(save).toHaveBeenCalledExactlyOnceWith({ theme: Theme.DARK });
      expect(onState).toHaveBeenLastCalledWith(ThemeSaveState.SAVED);
      expect(applyTheme).toHaveBeenCalledTimes(1);
    });

    it("restores the theme the server holds when the write fails, and says so", async () => {
      const subject = await signedIn(Theme.LIGHT);
      const failure = new Error("refused");
      save.mockRejectedValue(failure);

      await subject.choose(Theme.DARK, Theme.LIGHT);

      expect(applyTheme.mock.calls).toEqual([[Theme.DARK], [Theme.LIGHT]]);
      expect(onState).toHaveBeenLastCalledWith(ThemeSaveState.FAILED);
      expect(onSaveFailure).toHaveBeenCalledExactlyOnceWith(failure);
    });

    it("restores the last theme that was saved, not the one the session started with", async () => {
      const subject = await signedIn(Theme.LIGHT);
      save.mockResolvedValueOnce(undefined);
      await subject.choose(Theme.DARK, Theme.LIGHT);
      applyTheme.mockClear();
      save.mockRejectedValueOnce(new Error("refused"));

      await subject.choose(Theme.SYSTEM, Theme.DARK);

      expect(applyTheme.mock.calls).toEqual([[Theme.SYSTEM], [Theme.DARK]]);
    });

    it("falls back to the theme shown before the choice when the server never answered", async () => {
      read.mockRejectedValue(new Error("unreachable"));
      const subject = sync();
      await subject.start(Theme.SYSTEM, read());
      save.mockRejectedValue(new Error("refused"));

      await subject.choose(Theme.DARK, Theme.SYSTEM);

      expect(applyTheme.mock.calls).toEqual([[Theme.DARK], [Theme.SYSTEM]]);
    });

    it("sends only the last of several quick choices, after the write in flight", async () => {
      const subject = await signedIn(Theme.LIGHT);
      const first = deferred<void>();
      save.mockReturnValueOnce(first.promise).mockResolvedValueOnce(undefined);

      const one = subject.choose(Theme.DARK, Theme.LIGHT);
      await Promise.resolve();
      const two = subject.choose(Theme.SYSTEM, Theme.DARK);
      const three = subject.choose(Theme.LIGHT, Theme.SYSTEM);
      first.resolve();
      await Promise.all([one, two, three]);

      expect(save.mock.calls).toEqual([[{ theme: Theme.DARK }], [{ theme: Theme.LIGHT }]]);
      expect(onState).toHaveBeenLastCalledWith(ThemeSaveState.SAVED);
    });

    it("leaves a failed write to the later choice that replaced it", async () => {
      const subject = await signedIn(Theme.LIGHT);
      const first = deferred<void>();
      save.mockReturnValueOnce(first.promise).mockResolvedValueOnce(undefined);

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
      expect(save).not.toHaveBeenCalled();
      expect(applyTheme).toHaveBeenCalledExactlyOnceWith(Theme.DARK);
    });

    it("does not undo the device theme for a write that fails afterwards", async () => {
      const subject = await signedIn(Theme.LIGHT);
      const slowWrite = deferred<void>();
      save.mockReturnValue(slowWrite.promise);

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
