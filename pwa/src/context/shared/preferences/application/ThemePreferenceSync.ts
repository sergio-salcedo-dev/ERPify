import type { Theme } from "@/context/shared/theme/domain/Theme";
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
  onState: (state: ThemeSaveState) => void;
  onSaveFailure: (error: unknown) => void;
  onReadFailure: (error: unknown) => void;
}

/**
 * Keeps the theme applied on this device and the one the server holds for the signed-in person in
 * step. The server is the source of truth: its value is applied when a person signs in, and a
 * choice made here is applied at once, then stored. A choice the server refuses is undone.
 *
 * Nobody signed in means nothing is requested, and a choice stays on the device.
 */
export class ThemePreferenceSync {
  /** The theme the server last acknowledged for the signed-in person; `null` until it answers. */
  private confirmed: Theme | null = null;

  private signedIn = false;

  /** Bumped when the signed-in person changes, so an answer for the previous one is dropped. */
  private person = 0;

  /** Bumped on every choice, so only the latest one decides what is shown. */
  private choice = 0;

  /** Writes leave one at a time, in the order they were chosen. */
  private writes: Promise<void> = Promise.resolve();

  /** Applies a theme on this device; nothing until {@link applyWith} hands one over. */
  private applyTheme: (theme: Theme) => void = () => undefined;

  constructor(private readonly ports: ThemePreferenceSyncPorts) {}

  /**
   * Hands over the way to apply a theme on this device. Separate from the constructor because the
   * theming library replaces its setter over time, while this object has to outlive every one of
   * them: a new instance would forget what the server acknowledged and read it again.
   */
  applyWith(applyTheme: (theme: Theme) => void): void {
    this.applyTheme = applyTheme;
  }

  /** A person signed in: read what the server holds for them and apply it. */
  async start(): Promise<void> {
    const person = ++this.person;
    const choice = this.choice;
    this.signedIn = true;
    this.confirmed = null;

    try {
      const { theme } = await this.ports.repository().read();
      if (person !== this.person) return;
      this.confirmed = theme;
      // A choice made while the read was in flight is newer than what the read saw.
      if (choice === this.choice) this.applyTheme(theme);
    } catch (error) {
      if (person === this.person) this.ports.onReadFailure(error);
    }
  }

  /** Nobody is signed in any more. The theme applied on the device stays. */
  stop(): void {
    this.person++;
    this.signedIn = false;
    this.confirmed = null;
    this.ports.onState(ThemeSaveState.IDLE);
  }

  /**
   * @param current the theme applied when the choice was made, restored if the write fails before
   *   the server has ever answered
   */
  choose(next: Theme, current: Theme): Promise<void> {
    this.applyTheme(next);
    if (!this.signedIn) return Promise.resolve();

    const person = this.person;
    const choice = ++this.choice;
    this.ports.onState(ThemeSaveState.SAVING);

    this.writes = this.writes.then(async () => {
      // Replaced by a later choice, or by another person, before it was sent.
      if (person !== this.person || choice !== this.choice) return;

      try {
        const saved = await this.ports.repository().replace({ theme: next });
        if (person !== this.person) return;
        this.confirmed = saved.theme;
        if (choice === this.choice) this.ports.onState(ThemeSaveState.SAVED);
      } catch (error) {
        // A later choice is already on its way and will decide what is shown.
        if (person !== this.person || choice !== this.choice) return;
        this.applyTheme(this.confirmed ?? current);
        this.ports.onState(ThemeSaveState.FAILED);
        this.ports.onSaveFailure(error);
      }
    });

    return this.writes;
  }
}
