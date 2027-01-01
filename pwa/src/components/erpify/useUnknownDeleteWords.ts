import type { ProblemDetails } from "@/context/shared/error/domain/ProblemDetails";
import { isOutcomeUnknown } from "@/context/shared/http-client/domain/isOutcomeUnknown";
import { useSurfaceTranslations } from "@/context/shared/i18n/infrastructure/ui/useSurfaceTranslations";
import type { SurfaceWords } from "./useProblemText";

/**
 * The words of a delete nobody can say was carried out: the problem itself only tells of a lost connection, and the
 * record may be gone. Its owner offers the refresh that settles it. A delete that was refused keeps its own words.
 */
export function useUnknownDeleteWords(
  problem: ProblemDetails | undefined | null,
  { noun, many = false }: Readonly<{ noun: string; many?: boolean }>,
): SurfaceWords | undefined {
  const t = useSurfaceTranslations("components");
  if (!problem || !isOutcomeUnknown(problem)) return undefined;
  return many
    ? { title: t("delete.unknownMany"), detail: t("delete.unknownManyDetail") }
    : { title: t("delete.unknownTitle", { noun }), detail: t("delete.unknownDetail") };
}
