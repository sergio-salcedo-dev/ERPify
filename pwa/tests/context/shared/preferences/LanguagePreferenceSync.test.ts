import { beforeEach, describe, expect, it, vi } from "vitest";
import { Locale } from "@/context/shared/i18n/domain/Locale";
import { LanguagePreferenceSync } from "@/context/shared/preferences/application/LanguagePreferenceSync";
import type { DeviceLanguage } from "@/context/shared/preferences/domain/DeviceLanguage";
import type {
  PreferenceChoice,
  UserPreferences,
} from "@/context/shared/preferences/domain/UserPreferences";

const save = vi.fn<(choice: PreferenceChoice) => Promise<void>>();
const show = vi.fn<(language: Locale) => void>();
const onSaveFailure = vi.fn<(error: unknown) => void>();
const onAdoptionFailure = vi.fn<(error: unknown) => void>();

/** One browser: what it holds outlives every person who signs in on it. */
class Browser implements DeviceLanguage {
  constructor(
    public held: Locale | null = null,
    public unclaimed = false,
  ) {}
  chosen = () => this.held;
  isUnclaimed = () => this.unclaimed;
  markUnclaimed = () => {
    this.unclaimed = true;
  };
  claim = () => {
    this.unclaimed = false;
  };
}

function page(browser: Browser): LanguagePreferenceSync {
  const subject = new LanguagePreferenceSync({
    repository: () => ({ read: vi.fn(), save }),
    device: browser,
    onAdoptionFailure,
  });
  subject.showWith((language) => {
    browser.held = language;
    show(language);
  });
  subject.reportSaveFailureWith(onSaveFailure);
  return subject;
}

/** What a switcher does: the browser holds the choice before the preferences hear of it. */
function press(subject: LanguagePreferenceSync, browser: Browser, language: Locale): Promise<void> {
  browser.held = language;
  return subject.choose(language);
}

function stored(language: Locale | null): Promise<UserPreferences> {
  return Promise.resolve({ theme: null, language });
}

function slow<T>(): { promise: Promise<T>; resolve: (value: T) => void; reject: () => void } {
  let resolve!: (value: T) => void;
  let reject!: () => void;
  const promise = new Promise<T>((res, rej) => {
    resolve = res;
    reject = () => rej(new Error("refused"));
  });
  return { promise, resolve, reject };
}

beforeEach(() => {
  vi.resetAllMocks();
  save.mockResolvedValue(undefined);
});

describe("LanguagePreferenceSync", () => {
  describe("when a person with a stored language signs in", () => {
    it.each([
      ["a browser that never chose", null, false],
      ["a browser somebody left in another language", Locale.EN, false],
      ["a browser where another language was picked on an earlier visit", Locale.EN, true],
      ["a browser already in that language", Locale.ES, false],
    ])("%s is put in it, and nothing is written back", async (_case, held, unclaimed) => {
      const browser = new Browser(held, unclaimed);

      await page(browser).start(stored(Locale.ES));

      expect(show).toHaveBeenCalledExactlyOnceWith(Locale.ES);
      expect(save).not.toHaveBeenCalled();
      expect(browser.unclaimed).toBe(false);
    });

    it("lets the language picked on this page just before win, and stores it", async () => {
      const browser = new Browser(null);
      const subject = page(browser);
      await press(subject, browser, Locale.EN);
      expect(save).not.toHaveBeenCalled();

      await subject.start(stored(Locale.ES));

      expect(save).toHaveBeenCalledExactlyOnceWith({ language: Locale.EN });
      expect(show).not.toHaveBeenCalled();
      expect(browser.unclaimed).toBe(false);
    });

    it("lets a language chosen later in another tab win over the one picked on this page", async () => {
      const browser = new Browser(null);
      const subject = page(browser);
      await press(subject, browser, Locale.EN);
      // The other tab: signed out too, so it leaves the browser unclaimed.
      browser.held = Locale.ES;

      await subject.start(stored(null));

      expect(save).toHaveBeenCalledExactlyOnceWith({ language: Locale.ES });
      expect(browser.held).toBe(Locale.ES);
    });

    it("does not store a pick that another person already took in another tab", async () => {
      const browser = new Browser(null);
      const subject = page(browser);
      await press(subject, browser, Locale.EN);
      await page(browser).start(stored(null));
      save.mockClear();

      await subject.start(stored(Locale.ES));

      expect(save).not.toHaveBeenCalled();
      expect(show).toHaveBeenCalledExactlyOnceWith(Locale.ES);
    });

    it("does not let a slow read undo a choice made while it was in flight", async () => {
      const browser = new Browser(Locale.EN);
      const subject = page(browser);
      const answer = slow<UserPreferences>();

      const started = subject.start(answer.promise);
      // The language already on screen, confirmed: the browser holds the same as before.
      const chosen = press(subject, browser, Locale.EN);
      answer.resolve({ theme: null, language: Locale.ES });
      await Promise.all([started, chosen]);

      expect(show).not.toHaveBeenCalled();
      expect(save).toHaveBeenCalledExactlyOnceWith({ language: Locale.EN });
    });

    it("does not let a slow read undo a choice made meanwhile in another tab", async () => {
      const browser = new Browser(Locale.ES);
      const answer = slow<UserPreferences>();

      const started = page(browser).start(answer.promise);
      browser.held = Locale.EN;
      answer.resolve({ theme: null, language: Locale.ES });
      await started;

      expect(show).not.toHaveBeenCalled();
      expect(browser.held).toBe(Locale.EN);
    });

    it("drops the answer meant for a person who has signed out since", async () => {
      const browser = new Browser(Locale.EN);
      const subject = page(browser);
      const answer = slow<UserPreferences>();

      const started = subject.start(answer.promise);
      subject.stop();
      answer.resolve({ theme: null, language: Locale.ES });
      await started;

      expect(show).not.toHaveBeenCalled();
    });

    it("leaves the browser as it is when the preferences cannot be read", async () => {
      const browser = new Browser(Locale.EN, true);

      await page(browser).start(Promise.reject(new Error("unreachable")));

      expect(show).not.toHaveBeenCalled();
      expect(save).not.toHaveBeenCalled();
      expect(browser.held).toBe(Locale.EN);
    });
  });

  describe("when a person who never chose signs in", () => {
    it("takes over, once, the language chosen on this browser with nobody signed in", async () => {
      const browser = new Browser(Locale.EN, true);

      await page(browser).start(stored(null));

      expect(save).toHaveBeenCalledExactlyOnceWith({ language: Locale.EN });
      expect(show).not.toHaveBeenCalled();
      expect(browser.unclaimed).toBe(false);
    });

    it("stores nothing when the browser only negotiated its language", async () => {
      await page(new Browser(null)).start(stored(null));

      expect(save).not.toHaveBeenCalled();
      expect(show).not.toHaveBeenCalled();
    });

    it("does not inherit the language another account left on the browser", async () => {
      const browser = new Browser(null);
      const subject = page(browser);
      await subject.start(stored(Locale.EN));
      subject.stop();
      expect(browser.held).toBe(Locale.EN);

      await subject.start(stored(null));

      expect(save).not.toHaveBeenCalled();
    });

    it("stays quiet when the language cannot be stored, and never tries again", async () => {
      const failure = new Error("unreachable");
      save.mockRejectedValueOnce(failure);
      const browser = new Browser(Locale.EN, true);

      await page(browser).start(stored(null));
      expect(onAdoptionFailure).toHaveBeenCalledExactlyOnceWith(failure);
      expect(onSaveFailure).not.toHaveBeenCalled();

      await page(browser).start(stored(null));
      expect(save).toHaveBeenCalledOnce();
    });
  });

  describe("never stores the choice of one person in the account of the next", () => {
    const refused = new Error("refused");

    it.each<[string, (subject: LanguagePreferenceSync, browser: Browser) => Promise<void>]>([
      [
        "picked on the page, refused at sign-in",
        async (subject, browser) => {
          await press(subject, browser, Locale.EN);
          save.mockRejectedValueOnce(refused);
          await subject.start(stored(null));
        },
      ],
      [
        "adopted from an earlier visit, still being stored at sign-out",
        async (subject, browser) => {
          browser.held = Locale.EN;
          browser.unclaimed = true;
          save.mockReturnValueOnce(new Promise(() => undefined));
          void subject.start(stored(null));
          await Promise.resolve();
          await Promise.resolve();
        },
      ],
      [
        "left by an earlier visit, unread account, choice refused",
        async (subject, browser) => {
          browser.held = Locale.ES;
          browser.unclaimed = true;
          await subject.start(Promise.reject(new Error("unreachable")));
          save.mockRejectedValueOnce(refused);
          await press(subject, browser, Locale.EN);
        },
      ],
    ])("%s", async (_case, firstPerson) => {
      const browser = new Browser(null);
      const subject = page(browser);
      await firstPerson(subject, browser);
      subject.stop();
      save.mockClear();

      // The next person, after a page load: nothing carried in memory, only what the browser holds.
      await page(browser).start(stored(null));

      expect(save).not.toHaveBeenCalled();
      expect(show).not.toHaveBeenCalled();
    });
  });

  it("puts each of two people who share a browser in their own language", async () => {
    const browser = new Browser(null);
    const subject = page(browser);

    await subject.start(stored(Locale.EN));
    subject.stop();
    await subject.start(stored(Locale.ES));

    expect(show.mock.calls).toEqual([[Locale.EN], [Locale.ES]]);
    expect(save).not.toHaveBeenCalled();
  });

  describe("when a signed-in person chooses a language", () => {
    async function signedIn(browser: Browser): Promise<LanguagePreferenceSync> {
      const subject = page(browser);
      await subject.start(stored(Locale.ES));
      show.mockClear();
      return subject;
    }

    it("stores it, and shows nothing again since it is already on screen", async () => {
      const browser = new Browser(Locale.ES);
      const subject = await signedIn(browser);

      await press(subject, browser, Locale.EN);

      expect(save).toHaveBeenCalledExactlyOnceWith({ language: Locale.EN });
      expect(show).not.toHaveBeenCalled();
      expect(browser.unclaimed).toBe(false);
    });

    it("keeps the page in it and says so when the account did not take it", async () => {
      const browser = new Browser(Locale.ES);
      const subject = await signedIn(browser);
      const failure = new Error("refused");
      save.mockRejectedValue(failure);

      await press(subject, browser, Locale.EN);

      expect(onSaveFailure).toHaveBeenCalledExactlyOnceWith(failure);
      expect(show).not.toHaveBeenCalled();
      expect(browser.held).toBe(Locale.EN);
    });

    it("sends only the last of several quick choices, after the write in flight", async () => {
      const browser = new Browser(Locale.ES);
      const subject = await signedIn(browser);
      const first = slow<void>();
      save.mockReturnValueOnce(first.promise);

      const one = press(subject, browser, Locale.EN);
      await Promise.resolve();
      const two = press(subject, browser, Locale.ES);
      const three = press(subject, browser, Locale.EN);
      first.reject();
      await Promise.all([one, two, three]);

      expect(save.mock.calls).toEqual([[{ language: Locale.EN }], [{ language: Locale.EN }]]);
      expect(onSaveFailure).not.toHaveBeenCalled();
    });

    it("says nothing about a write that fails once they have signed out", async () => {
      const browser = new Browser(Locale.ES);
      const subject = await signedIn(browser);
      const write = slow<void>();
      save.mockReturnValueOnce(write.promise);

      const chosen = press(subject, browser, Locale.EN);
      await Promise.resolve();
      subject.stop();
      write.reject();
      await chosen;

      expect(onSaveFailure).not.toHaveBeenCalled();
      expect(browser.held).toBe(Locale.EN);
    });
  });
});
