import { act, fireEvent, screen } from "@testing-library/react";
import { expect, vi } from "vitest";

/** Presses the copy control and reads what reached the clipboard. */
export async function copies(testId: string, text: string): Promise<void> {
  const writeText = vi.fn(() => Promise.resolve());
  vi.stubGlobal("navigator", { ...globalThis.navigator, clipboard: { writeText } });
  try {
    await act(async () => fireEvent.click(screen.getByTestId(testId)));
    expect(writeText).toHaveBeenCalledWith(text);
  } finally {
    vi.unstubAllGlobals();
  }
}
