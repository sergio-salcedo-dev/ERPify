/**
 * An absent `resourceErased` reads as erased, never as a live identifier. Only absence is defaulted: the parameter
 * type refuses a `null` the API might come to state.
 */
export function readResourceErased(stated: boolean | undefined): boolean {
  return stated ?? true;
}
