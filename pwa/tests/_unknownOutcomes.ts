import type { ProblemDetails } from "@/context/shared/error/domain/ProblemDetails";

/** The failures after which nobody can say whether the act was carried out: no answer, and a gateway's bare 502. */
export const UNKNOWN_OUTCOMES: readonly (readonly [string, ProblemDetails])[] = [
  [
    "network error",
    {
      type: "network-error",
      title: "Could not reach the server",
      detail: "Check your connection and try again.",
      status: 0,
      instance: "i-network",
      "correlation-id": "c-network",
    },
  ],
  [
    "bare 502",
    {
      type: "about:blank",
      title: "HTTP 502",
      status: 502,
      instance: "i-gateway",
      "correlation-id": "c-gateway",
    },
  ],
];
