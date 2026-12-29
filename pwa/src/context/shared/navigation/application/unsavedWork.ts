/**
 * Whether leaving this document now would lose something: one question per surface that can hold such a thing, asked at
 * the moment somebody is about to leave. A module and not a React context, because who asks and who answers sit in
 * different trees.
 */
const questions = new Set<() => boolean>();

export function registerUnsavedWork(isThereAny: () => boolean): () => void {
  questions.add(isThereAny);
  return () => {
    questions.delete(isThereAny);
  };
}

export function hasUnsavedWork(): boolean {
  return [...questions].some((isThereAny) => isThereAny());
}
