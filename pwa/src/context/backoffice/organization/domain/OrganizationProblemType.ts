/**
 * Problem `type`s of the organization read routes that the page tells apart. Byte-identical to what the API
 * answers; copy the string, never re-spell it.
 */
export const OrganizationProblemType = {
  /** The signed-in user has no membership, so there is no organization to read. Retrying cannot help. */
  NOT_FOUND: "organization-not-found",
} as const;
