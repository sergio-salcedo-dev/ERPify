import type { ProblemDetails } from "@/context/shared/error/domain/ProblemDetails";

/** What a row can do to a pending invitation. */
export type InvitationAct = "resend" | "revoke";

/** Says which act failed, because the words of an unknown outcome are the act's. */
export type OnInvitationActionFailed = (problem: ProblemDetails, act: InvitationAct) => void;
