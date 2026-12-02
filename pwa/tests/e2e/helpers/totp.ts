import { createHmac } from "node:crypto";

/**
 * RFC 6238 as the API implements it (HMAC-SHA1, 6 digits, 30-second step), computed in the test from the secret the
 * enrolment showed — the way an authenticator app would. No dependency: the algorithm is a dozen lines over
 * `node:crypto`, and adding a TOTP package for a test would be the tree's only one.
 */
const STEP_SECONDS = 30;
const DIGITS = 6;
const BASE32_ALPHABET = "ABCDEFGHIJKLMNOPQRSTUVWXYZ234567";

function base32Decode(encoded: string): Buffer {
  const clean = encoded.replace(/=+$/u, "").replace(/\s/gu, "").toUpperCase();
  let bits = 0;
  let value = 0;
  const bytes: number[] = [];
  for (const char of clean) {
    const index = BASE32_ALPHABET.indexOf(char);
    if (index < 0) throw new Error("not a base32 secret");
    value = (value << 5) | index;
    bits += 5;
    if (bits >= 8) {
      bytes.push((value >>> (bits - 8)) & 0xff);
      bits -= 8;
    }
  }
  return Buffer.from(bytes);
}

/** The step a given instant falls in. */
export function totpStep(atMs: number = Date.now()): number {
  return Math.floor(atMs / 1000 / STEP_SECONDS);
}

/** The code for `step` under the base32 `secret`. */
export function totpCode(secret: string, step: number = totpStep()): string {
  const counter = Buffer.alloc(8);
  counter.writeBigUInt64BE(BigInt(step));
  const digest = createHmac("sha1", base32Decode(secret)).update(counter).digest();
  const offset = digest[digest.length - 1] & 0x0f;
  const binary =
    ((digest[offset] & 0x7f) << 24) |
    (digest[offset + 1] << 16) |
    (digest[offset + 2] << 8) |
    digest[offset + 3];
  return String(binary % 10 ** DIGITS).padStart(DIGITS, "0");
}

/**
 * A code from a step strictly after `usedStep`. The API accepts a step once and refuses any step at or before the
 * last accepted one, so a second sign-in inside the same 30 seconds must wait for the next step.
 */
export async function freshTotpCode(
  secret: string,
  usedStep: number,
): Promise<{ code: string; step: number }> {
  let step = totpStep();
  while (step <= usedStep) {
    await new Promise((resolve) => setTimeout(resolve, 1_000));
    step = totpStep();
  }
  return { code: totpCode(secret, step), step };
}
