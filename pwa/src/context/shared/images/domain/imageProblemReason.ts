import type { ProblemDetails } from "@/context/shared/error/domain/ProblemDetails";
import { NETWORK_ERROR, REQUEST_TIMEOUT } from "@/context/shared/http-client/domain/HttpClient";
import { HttpStatus } from "@/context/shared/http-client/domain/HttpStatus";
import { isOutcomeUnknown } from "@/context/shared/http-client/domain/isOutcomeUnknown";
import { ImageProblemType } from "./ImageProblemType";

const INVALID_UUID = "invalid-uuid";

/** What a failed image write or removal comes down to for the person who asked for it. */
export const ImageProblemReason = {
  LENGTH_REQUIRED: "length-required",
  TOO_LARGE: "too-large",
  UNSUPPORTED_TYPE: "unsupported-type",
  INVALID: "invalid",
  NETWORK: "network",
  TIMEOUT: "timeout",
  UNCONFIRMED: "unconfirmed",
  UNIDENTIFIED: "unidentified",
  SIGNED_OUT: "signed-out",
  FORBIDDEN: "forbidden",
  GONE: "gone",
  THROTTLED: "throttled",
  NOT_SAVED: "not-saved",
  NOT_REMOVED: "not-removed",
} as const;

export type ImageProblemReason = (typeof ImageProblemReason)[keyof typeof ImageProblemReason];

const REASON_BY_TYPE: ReadonlyMap<string, ImageProblemReason> = new Map<string, ImageProblemReason>(
  [
    [ImageProblemType.LENGTH_REQUIRED, ImageProblemReason.LENGTH_REQUIRED],
    [ImageProblemType.TOO_LARGE, ImageProblemReason.TOO_LARGE],
    [ImageProblemType.UNSUPPORTED_TYPE, ImageProblemReason.UNSUPPORTED_TYPE],
    [ImageProblemType.INVALID, ImageProblemReason.INVALID],
    [NETWORK_ERROR, ImageProblemReason.NETWORK],
    [REQUEST_TIMEOUT, ImageProblemReason.TIMEOUT],
    [INVALID_UUID, ImageProblemReason.UNIDENTIFIED],
  ],
);

/**
 * The outcomes told by status alone. The image refusals are here as well as above because a proxy or the
 * edge matcher refuses before the application can mint its own `type`: those arrive as `about:blank`.
 */
const REASON_BY_STATUS: ReadonlyMap<number, ImageProblemReason> = new Map<
  number,
  ImageProblemReason
>([
  [HttpStatus.TOO_MANY_REQUESTS, ImageProblemReason.THROTTLED],
  [HttpStatus.UNAUTHORIZED, ImageProblemReason.SIGNED_OUT],
  [HttpStatus.FORBIDDEN, ImageProblemReason.FORBIDDEN],
  [HttpStatus.NOT_FOUND, ImageProblemReason.GONE],
  [HttpStatus.LENGTH_REQUIRED, ImageProblemReason.LENGTH_REQUIRED],
  [HttpStatus.CONTENT_TOO_LARGE, ImageProblemReason.TOO_LARGE],
  [HttpStatus.UNSUPPORTED_MEDIA_TYPE, ImageProblemReason.UNSUPPORTED_TYPE],
  [HttpStatus.UNPROCESSABLE_ENTITY, ImageProblemReason.INVALID],
]);

export const ImageAction = {
  SAVE: "save",
  REMOVE: "remove",
} as const;

export type ImageAction = (typeof ImageAction)[keyof typeof ImageAction];

const FALLBACK: Record<ImageAction, ImageProblemReason> = {
  [ImageAction.SAVE]: ImageProblemReason.NOT_SAVED,
  [ImageAction.REMOVE]: ImageProblemReason.NOT_REMOVED,
};

/**
 * Why an image write or removal failed. The image types speak for themselves and are routed on
 * `type`; the outcomes that reuse a type other routes also mint (401, 403, 404, 429) are routed on
 * status, because the owner's not-found `type` differs per consumer and a list of them would be a
 * copy of every consumer's constants. `action` only picks the fallback.
 */
export function imageProblemReason(
  problem: ProblemDetails,
  action: ImageAction = ImageAction.SAVE,
): ImageProblemReason {
  return (
    REASON_BY_TYPE.get(problem.type) ??
    REASON_BY_STATUS.get(problem.status) ??
    (isOutcomeUnknown(problem) ? ImageProblemReason.UNCONFIRMED : FALLBACK[action])
  );
}
