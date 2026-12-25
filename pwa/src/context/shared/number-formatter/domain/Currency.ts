/**
 * The currencies an amount may be held in, each with the decimals its amounts are written with.
 *
 * The decimals are stated rather than left to the runtime: its locale data gives some currencies the digits
 * of their cash (none for HUF or COP), which drops cents the amount has, and runtimes differ on them.
 */
export const CURRENCY_DECIMALS = { EUR: 2 } as const;

export type Currency = keyof typeof CURRENCY_DECIMALS;
