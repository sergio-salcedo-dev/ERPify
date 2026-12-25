/**
 * The organization the signed-in user belongs to, as the API publishes it: what the aggregate holds and
 * nothing more. There is no legal or fiscal profile here because the API has none.
 */
export interface Organization {
  id: string;
  name: string;
  createdAt: string;
  updatedAt: string;
}
