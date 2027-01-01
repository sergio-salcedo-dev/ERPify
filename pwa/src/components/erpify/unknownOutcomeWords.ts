import type { ProblemDetails } from "@/context/shared/error/domain/ProblemDetails";
import { isOutcomeUnknown } from "@/context/shared/http-client/domain/isOutcomeUnknown";
import type { SurfaceWords } from "./useProblemText";

/**
 * The words of the act, for a `<MutationError>` whose problem leaves it unknown whether the act was carried out: the
 * problem itself only tells of a lost connection. A refusal keeps its own words.
 */
export function unknownOutcomeWords(
  problem: ProblemDetails,
  words: SurfaceWords,
): SurfaceWords | undefined {
  return isOutcomeUnknown(problem) ? words : undefined;
}
