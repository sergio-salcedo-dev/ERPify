import { StatusBadge, type StatusBadgeVariant } from "@/components/erpify";
import { SystemStatus } from "@/context/shared/system-status/domain/SystemStatus";
import { useSystemStatusWords } from "@/context/shared/system-status/infrastructure/ui/useSystemStatusWords";

const BADGE_VARIANT: Record<SystemStatus, StatusBadgeVariant> = {
  [SystemStatus.CHECKING]: "neutral",
  [SystemStatus.OPERATIONAL]: "success",
  [SystemStatus.DEGRADED]: "warning",
  [SystemStatus.DISRUPTED]: "danger",
};

interface HealthComponentRowProps {
  name: string;
  status: SystemStatus;
  testId?: string;
}

export function HealthComponentRow({ name, status, testId }: Readonly<HealthComponentRowProps>) {
  const words = useSystemStatusWords();
  return (
    <div
      data-testid={testId}
      className="health-component-row border-border flex items-center justify-between border-b py-4 last:border-b-0"
    >
      <span className="health-component-row__name text-foreground font-medium">{name}</span>
      <StatusBadge variant={BADGE_VARIANT[status]} label={words.label(status)} />
    </div>
  );
}
