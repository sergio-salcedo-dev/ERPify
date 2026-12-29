let pending: Promise<void> | null = null;

/**
 * The change of organization this page has asked for and has no answer to, or `null`. It resolves once there is one,
 * whatever it says, and never rejects: whoever ends the session waits for it, or would end the one being left while the
 * answer brings another.
 */
export function pendingOrganizationSwitch(): Promise<void> | null {
  return pending;
}

/** Runs the request of a switch, known as pending until it is answered. */
export async function whilePending(request: Promise<void>): Promise<void> {
  const settled = request.then(
    () => undefined,
    () => undefined,
  );
  pending = settled;
  try {
    await request;
  } finally {
    if (pending === settled) pending = null;
  }
}
