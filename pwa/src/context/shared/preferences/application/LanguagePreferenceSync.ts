import type { Locale } from "@/context/shared/i18n/domain/Locale";
import type { DeviceLanguage } from "../domain/DeviceLanguage";
import type { UserPreferences } from "../domain/UserPreferences";
import type { UserPreferencesRepository } from "../domain/UserPreferencesRepository";

export interface LanguagePreferenceSyncPorts {
  repository: () => UserPreferencesRepository;
  device: DeviceLanguage;
  /** The device's language could not be stored for a person who had none. Nothing changed for them. */
  onAdoptionFailure: (error: unknown) => void;
}

/**
 * Keeps the language of this browser and the one the server holds for the signed-in person in step.
 *
 * - A language the server holds wins over the one this browser was left in, whoever left it.
 * - A language picked on this page just before signing in is the person's latest word, as long as the
 *   browser still holds it: it is stored, and wins over what the server held.
 * - A person the server holds nothing for keeps the language of the browser. It is stored for them
 *   only if it was chosen here with nobody signed in; one that another account left behind, or that
 *   the browser merely asks for, says nothing about them.
 * - A language chosen signed out is taken by one person only. A write that fails is not tried again,
 *   because by then somebody else may be signed in.
 * - A choice made while signed in is already on screen when it gets here. If it cannot be stored the
 *   page stays as it is and the person is told that their account does not have it.
 */
export class LanguagePreferenceSync {
  /** The last language picked on this page with nobody signed in, stored once somebody is. */
  private pending: Locale | null = null;

  private signedIn = false;

  /** Bumped when the signed-in person changes, so an answer for the previous one is dropped. */
  private person = 0;

  /** Bumped on every choice, so only the latest one is stored and no older answer undoes it. */
  private choice = 0;

  /** Writes leave one at a time, in the order they were decided. */
  private writes: Promise<void> = Promise.resolve();

  /** Puts a language on this browser and the page; nothing until {@link showWith} hands one over. */
  private show: (language: Locale) => void = () => undefined;

  /** Tells the person a choice was not stored; nothing until {@link reportSaveFailureWith}. */
  private reportSaveFailure: (error: unknown) => void = () => undefined;

  constructor(private readonly ports: LanguagePreferenceSyncPorts) {}

  /** Separate from the constructor because it depends on the language the page is in, which changes. */
  showWith(show: (language: Locale) => void): void {
    this.show = show;
  }

  /** Separate from the constructor because the sentence follows the language of the page. */
  reportSaveFailureWith(report: (error: unknown) => void): void {
    this.reportSaveFailure = report;
  }

  /**
   * A person signed in.
   *
   * @param stored their preferences, asked for by the caller, who also reports a failed read
   */
  async start(stored: Promise<UserPreferences>): Promise<void> {
    const person = ++this.person;
    this.signedIn = true;

    const choice = this.choice;
    const held = this.ports.device.chosen();

    const pending = this.pending;
    this.pending = null;
    // Another tab may have changed the language since, or signed somebody else in with it.
    if (pending !== null && pending === held && this.ports.device.isUnclaimed()) {
      await this.store(pending, this.reportFailure);
      return;
    }

    let language: Locale | null;
    try {
      ({ language } = await stored);
    } catch {
      return;
    }
    // Chosen since, here or in another tab: that is newer than what this read saw.
    if (person !== this.person || choice !== this.choice) return;
    if (this.ports.device.chosen() !== held) return;

    if (language !== null) {
      this.ports.device.claim();
      this.show(language);
    } else if (held !== null && this.ports.device.isUnclaimed()) {
      await this.store(held, this.ports.onAdoptionFailure);
    }
  }

  /** Nobody is signed in any more. The language of the browser stays. */
  stop(): void {
    this.person++;
    this.signedIn = false;
  }

  /** A person chose a language this browser already holds. */
  async choose(language: Locale): Promise<void> {
    this.choice++;
    if (!this.signedIn) {
      this.pending = language;
      this.ports.device.markUnclaimed();
      return;
    }
    await this.store(language, this.reportFailure);
  }

  private readonly reportFailure = (error: unknown): void => this.reportSaveFailure(error);

  /** The person takes the choice at once: were it left unclaimed until the write ends, the next one could. */
  private store(language: Locale, onFailure: (error: unknown) => void): Promise<void> {
    this.ports.device.claim();
    const person = this.person;
    const choice = this.choice;
    const superseded = (): boolean => person !== this.person || choice !== this.choice;

    this.writes = this.writes.then(async () => {
      if (superseded()) return;
      try {
        await this.ports.repository().save({ language });
      } catch (error) {
        // A later choice is on its way and its own outcome is the one to tell.
        if (!superseded()) onFailure(error);
      }
    });
    return this.writes;
  }
}
