import type { ReactNode } from "react";

/** Stands for the element in a catalogue message: a private-use character no copy holds. */
export const SLOT = "\uE000";

interface SlottedMessageProps {
  /** A message whose argument was given as {@link SLOT}. */
  message: string;
  /** What is rendered in its place. */
  children: ReactNode;
}

/**
 * One translated sentence with an element inside it — an emphasised name, a link. The catalogue keeps the
 * whole sentence, so each language places the element where its own word order wants it, and no message
 * holds markup:
 *
 * `<SlottedMessage message={t("delete.question", { name: SLOT })}><b>{name}</b></SlottedMessage>`
 */
export function SlottedMessage({ message, children }: Readonly<SlottedMessageProps>) {
  const [before, after] = message.split(SLOT);
  return (
    <>
      {before}
      {children}
      {after}
    </>
  );
}
