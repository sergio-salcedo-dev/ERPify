"use client";

import { useMemo } from "react";
import {
  retryAfterSecondsOf,
  type ProblemDetails,
} from "@/context/shared/error/domain/ProblemDetails";
import { useSurfaceTranslations } from "@/context/shared/i18n/infrastructure/ui/useSurfaceTranslations";
import { ImageFileRefusal } from "@/context/shared/images/domain/checkImageFile";
import { MAX_IMAGE_MEGABYTES } from "@/context/shared/images/domain/imageLimits";
import {
  ImageProblemReason,
  imageProblemReason,
  type ImageAction,
} from "@/context/shared/images/domain/imageProblemReason";

interface ImageCopy {
  /** Why a picked file was refused before anything was sent. */
  refusal: (reason: ImageFileRefusal) => string;
  /** What a failed write or removal is told as — never the server's own words. */
  problem: (problem: ProblemDetails, action?: ImageAction) => string;
}

/** The words of an image field's refusals and failures, in the language of its surface. */
export function useImageCopy(): ImageCopy {
  const t = useSurfaceTranslations("components");

  return useMemo<ImageCopy>(() => {
    const throttled = (problem: ProblemDetails): string => {
      const seconds = retryAfterSecondsOf(problem);
      return seconds === null
        ? t("image.problem.throttled")
        : t("image.problem.throttledFor", { seconds });
    };

    return {
      refusal: (reason) => {
        switch (reason) {
          case ImageFileRefusal.EMPTY:
            return t("image.refusal.empty");
          case ImageFileRefusal.UNSUPPORTED_TYPE:
            return t("image.refusal.unsupportedType");
          case ImageFileRefusal.TOO_LARGE:
            return t("image.refusal.tooLarge", { megabytes: MAX_IMAGE_MEGABYTES });
        }
      },
      problem: (problem, action) => {
        switch (imageProblemReason(problem, action)) {
          case ImageProblemReason.LENGTH_REQUIRED:
            return t("image.problem.lengthRequired");
          case ImageProblemReason.TOO_LARGE:
            return t("image.problem.tooLarge", { megabytes: MAX_IMAGE_MEGABYTES });
          case ImageProblemReason.UNSUPPORTED_TYPE:
            return t("image.problem.unsupportedType");
          case ImageProblemReason.INVALID:
            return t("image.problem.invalid");
          case ImageProblemReason.NETWORK:
            return t("image.problem.network");
          case ImageProblemReason.TIMEOUT:
            return t("image.problem.timeout");
          case ImageProblemReason.UNCONFIRMED:
            return t("image.problem.unconfirmed");
          case ImageProblemReason.UNIDENTIFIED:
            return t("image.problem.unidentified");
          case ImageProblemReason.SIGNED_OUT:
            return t("image.problem.signedOut");
          case ImageProblemReason.FORBIDDEN:
            return t("image.problem.forbidden");
          case ImageProblemReason.GONE:
            return t("image.problem.gone");
          case ImageProblemReason.THROTTLED:
            return throttled(problem);
          case ImageProblemReason.NOT_SAVED:
            return t("image.problem.notSaved");
          case ImageProblemReason.NOT_REMOVED:
            return t("image.problem.notRemoved");
        }
      },
    };
  }, [t]);
}
