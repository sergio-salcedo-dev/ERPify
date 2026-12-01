"use client";

import type { ComponentProps } from "react";
import { Input } from "@/components/ui/input";

/**
 * The field a second-factor code is typed into: the six digits an authenticator shows, or one of the recovery codes
 * issued with it (`7KQ2-M9XH-4TVA`). Plain text rather than masked, because a code is spent the moment it is
 * accepted and the person reads it off another screen while typing it, and `one-time-code` lets the operating system
 * offer one it received.
 *
 * It still carries the three text-assist attributes `PasswordInput` owns, and for the same reason: a recovery code is
 * a credential until it is spent, and a cloud spell checker (Chrome's Enhanced Spell Check, Edge's Editor) uploads
 * what a text field holds while iOS capitalises and autocorrects it. `inputMode="text"` because a recovery code has
 * letters. They sit ahead of the spread so a caller can still override them; the type cannot be overridden.
 */
export function OneTimeCodeInput(props: Readonly<Omit<ComponentProps<"input">, "type">>) {
  return (
    <Input
      autoComplete="one-time-code"
      inputMode="text"
      spellCheck={false}
      autoCorrect="off"
      autoCapitalize="none"
      {...props}
      type="text"
    />
  );
}
