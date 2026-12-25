import { useTranslations } from "next-intl";
import { SystemStatus } from "@/context/shared/system-status/domain/SystemStatus";

export interface NamedComponentStatus {
  name: string;
  status: SystemStatus;
}

export interface SystemStatusWords {
  /** Headline shown in the aggregate banner. */
  headline: (status: SystemStatus) => string;
  /** Short label shown beside a component. */
  label: (status: SystemStatus) => string;
  /**
   * Every component named with its status, one sentence each, for a live region whose headline is the
   * worst of them. The aggregate is worst-wins, so a component moving under the maximum changes no
   * headline: this is the line that carries it.
   */
  rollCall: (components: readonly NamedComponentStatus[]) => string;
}

/** How a system status reads, in the reader's language. */
export function useSystemStatusWords(): SystemStatusWords {
  const t = useTranslations("systemStatus");

  const headlines: Record<SystemStatus, string> = {
    [SystemStatus.OPERATIONAL]: t("headline.operational"),
    [SystemStatus.DEGRADED]: t("headline.degraded"),
    [SystemStatus.DISRUPTED]: t("headline.disrupted"),
    [SystemStatus.CHECKING]: t("headline.checking"),
  };
  const labels: Record<SystemStatus, string> = {
    [SystemStatus.OPERATIONAL]: t("status.operational"),
    [SystemStatus.DEGRADED]: t("status.degraded"),
    [SystemStatus.DISRUPTED]: t("status.disrupted"),
    [SystemStatus.CHECKING]: t("status.checking"),
  };
  const sentence = ({ name, status }: NamedComponentStatus): string => {
    switch (status) {
      case SystemStatus.OPERATIONAL:
        return t("rollCall.operational", { name });
      case SystemStatus.DEGRADED:
        return t("rollCall.degraded", { name });
      case SystemStatus.DISRUPTED:
        return t("rollCall.disrupted", { name });
      case SystemStatus.CHECKING:
        return t("rollCall.checking", { name });
    }
  };

  return {
    headline: (status) => headlines[status],
    label: (status) => labels[status],
    rollCall: (components) => components.map(sentence).join(" "),
  };
}
