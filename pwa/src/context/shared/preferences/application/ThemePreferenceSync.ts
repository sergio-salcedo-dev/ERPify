import { Theme } from "@/context/shared/theme/domain/Theme";
import type { UnclaimedChoice } from "../domain/UnclaimedChoice";
import type { UserPreferences } from "../domain/UserPreferences";
import type { UserPreferencesRepository } from "../domain/UserPreferencesRepository";

export const ThemeSaveState = {
  IDLE: "idle",
  SAVING: "saving",
  SAVED: "saved",
  FAILED: "failed",
} as const;
export type ThemeSaveState = (typeof ThemeSaveState)[keyof typeof ThemeSaveState];

export interface ThemePreferenceSyncPorts {
  repository: () => UserPreferencesRepository;
  device: UnclaimedChoice;
  onState: (state: ThemeSaveState) => void;
  /** The device's theme could not be stored for a person who had none. Nothing changed for them. */
  onAdoptionFailure: (error: unknown) => void;
}

/**
 * Keeps the theme applied on this device and the one the server holds for the signed-in person in
 * step.
 *
 * - A theme the server holds wins: it is applied when the person signs in.
 * - A person the server holds nothing for keeps the theme of the device. An explicit one (light or
 *   dark) chosen here with nobody signed in is stored, so the account adopts it; one that another
 *   account left behind says nothing about them. A device that follows the system stores nothing,
 *   because that is what "nothing stored" already means.
 * - A theme chosen signed out is taken by one person only, whatever comes of storing it.
 * - A choice made here is applied at once, then stored; one the server refuses is undone.
 * - The latest choice always wins over an answer that was asked for earlier.
 *
 * Nobody signed in means nothing is requested; a choice made then stays on the device and is stored
 * if a person signs in while the page is still open and still shows it.
 */
export class ThemePreferenceSync {
  /** The theme the server last acknowledged for the signed-in person; `null` until it does. */
  private confirmed: Theme | null = null;

  /** The theme shown before the first choice the server has not acknowledged yet. */
  private beforeUnacknowledged: Theme | null = null;

  /** The last choice made with nobody signed in, stored once somebody is. */
  private pending: Theme | null = null;

  private signedIn = false;

  /** Bumped when the signed-in person changes, so an answer for the previous one is dropped. */
  private person = 0;

  /** Bumped on every choice, so only the latest one decides what is shown and stored. */
  private choice = 0;

  /** Writes leave one at a time, in the order they were decided. */
  private writes: Promise<void> = Promise.resolve();

  /** Applies a theme on this device; nothing until {@link applyWith} hands one over. */
  private applyTheme: (theme: Theme) => void = () => undefined;

  /** Tells the person a choice was undone; nothing until {@link reportSaveFailureWith} hands one over. */
  private reportSaveFailure: (error: unknown) => void = () => undefined;

  constructor(private readonly ports: ThemePreferenceSyncPorts) {}

  /**
   * Hands over the way to apply a theme on this device. Separate from the constructor because the
   * theming library replaces its setter over time, while this object has to outlive every one of
   * them: a new instance would forget what the server acknowledged and read it again.
   */
  applyWith(applyTheme: (theme: Theme) => void): void {
    this.applyTheme = applyTheme;
  }

  /**
   * Hands over the way to say that a choice was undone. Separate from the constructor for the same
   * reason: the sentence follows the language of the page, which can change while this object lives.
   */
  reportSaveFailureWith(report: (error: unknown) => void): void {
    this.reportSaveFailure = report;
  }

  /**
   * A person signed in.
   *
   * @param shown the theme this device shows at that moment
   * @param stored their preferences, asked for by the caller, who also reports a failed read
   */
  async start(shown: Theme, stored: Promise<UserPreferences>): Promise<void> {
    const person = ++this.person;
    const choice = this.choice;
    // Another tab may have changed the theme since, or signed somebody else in with it.
    const pending = this.pending === shown && this.ports.device.isUnclaimed() ? this.pending : null;
    this.signedIn = true;
    this.confirmed = null;
    this.beforeUnacknowledged = null;
    this.pending = null;

    if (pending !== null) {
      // Counts as a choice, so the read below neither applies nor trusts what it finds.
      this.choice++;
      this.adopt(pending, person);
    }

    try {
      const { theme } = await stored;
      // A choice made since is newer than what this read saw: it decides, not the read.
      if (person !== this.person || choice !== this.choice) return;

      if (theme === null) {
        if (shown !== Theme.SYSTEM && this.ports.device.isUnclaimed()) this.adopt(shown, person);
        return;
      }

      this.ports.device.claim();
      this.confirmed = theme;
      this.applyTheme(theme);
    } catch {
      // Nothing is known of the stored theme, so the one on the device stays.
    } finally {
      await this.writes;
    }
  }

  /** Nobody is signed in any more. The theme applied on the device stays. */
  stop(): void {
    this.person++;
    this.signedIn = false;
    this.confirmed = null;
    this.beforeUnacknowledged = null;
    this.ports.onState(ThemeSaveState.IDLE);
  }

  /**
   * @param current the theme shown when the choice was made
   */
  choose(next: Theme, current: Theme): Promise<void> {
    this.applyTheme(next);
    const choice = ++this.choice;

    if (!this.signedIn) {
      this.pending = next;
      this.ports.device.markUnclaimed();
      return Promise.resolve();
    }

    this.ports.device.claim();
    const person = this.person;
    this.beforeUnacknowledged ??= current;
    this.ports.onState(ThemeSaveState.SAVING);

    this.writes = this.writes.then(async () => {
      // Replaced by a later choice, or by another person, before it was sent.
      if (person !== this.person || choice !== this.choice) return;

      try {
        await this.ports.repository().save({ theme: next });
        if (person !== this.person) return;
        this.acknowledged(next);
        if (choice === this.choice) this.ports.onState(ThemeSaveState.SAVED);
      } catch (error) {
        // A later choice is already on its way and will decide what is shown.
        if (person !== this.person || choice !== this.choice) return;
        this.applyTheme(this.confirmed ?? this.beforeUnacknowledged ?? current);
        this.beforeUnacknowledged = null;
        this.ports.onState(ThemeSaveState.FAILED);
        this.reportSaveFailure(error);
      }
    });

    return this.writes;
  }

  /**
   * Stores a theme the device already shows, so the account takes it over. Nothing changes on the
   * device whatever the outcome, which is why a failure is not reported as a choice that was undone.
   */
  private adopt(theme: Theme, person: number): void {
    const choice = this.choice;
    this.ports.device.claim();

    this.writes = this.writes.then(async () => {
      if (person !== this.person || choice !== this.choice) return;

      try {
        await this.ports.repository().save({ theme });
        if (person === this.person) this.acknowledged(theme);
      } catch (error) {
        if (person === this.person) this.ports.onAdoptionFailure(error);
      }
    });
  }

  private acknowledged(theme: Theme): void {
    this.confirmed = theme;
    this.beforeUnacknowledged = null;
  }
}
