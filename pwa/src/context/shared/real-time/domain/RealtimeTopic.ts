/**
 * A topic as a page asks for it: the name the authorize answer gives it and, for a topic about one record, that
 * record's id. The address belongs to the API, because it carries the organization the session acts for.
 */
export interface RealtimeTopic<TName extends string = string> {
  readonly name: TName;
  readonly id?: string;
}

const PLACEHOLDER = /\{[A-Za-z]+\}/;

/**
 * The addresses the API's answer gives these topics, or null when it does not give every one of them: an API that
 * answers no topics yet, or one whose names moved.
 */
export function addressesOf(answer: unknown, topics: readonly RealtimeTopic[]): string[] | null {
  const data = (answer as { data?: unknown } | null | undefined)?.data;
  if (typeof data !== "object" || data === null) {
    return null;
  }

  const addresses: string[] = [];
  for (const { name, id } of topics) {
    const given = (data as Record<string, unknown>)[name];
    if (typeof given !== "string" || given === "") {
      return null;
    }
    // The hub compares topics byte by byte and the API writes ids in lower case.
    const address = id === undefined ? given : given.replace(PLACEHOLDER, id.toLowerCase());
    if (PLACEHOLDER.test(address)) {
      return null;
    }
    addresses.push(address);
  }

  return addresses;
}
