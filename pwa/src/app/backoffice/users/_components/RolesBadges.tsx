import { StatusBadge } from "@/components/erpify";
import { Role } from "@/context/shared/access/domain/Role";
import { ROLE_LABEL } from "../_lib/userLabels";

// Most privileged first, so the two badges that fit are the ones that matter: an `ADMIN` held third in the
// stored order must not be the role folded into "+1". A token this build does not know sorts last.
const BY_PRIVILEGE: readonly string[] = [
  Role.ADMIN,
  Role.MANAGER,
  Role.EDITOR,
  Role.VIEWER,
  Role.AUDIT_READER,
];

function rank(role: string): number {
  const index = BY_PRIVILEGE.indexOf(role);
  return index === -1 ? BY_PRIVILEGE.length : index;
}

// The roles arrive from the API as strings the type only promises: a role added server-side reaches this
// build before its label does, and it is shown as its raw token rather than as an empty badge.
function labelOf(role: string): string {
  return (ROLE_LABEL as Record<string, string | undefined>)[role] ?? role;
}

export function RolesBadges({ roles, testId }: Readonly<{ roles: Role[]; testId?: string }>) {
  const ordered = [...roles].sort((a, b) => rank(a) - rank(b));
  const shown = ordered.slice(0, 2);
  const extra = ordered.length - shown.length;
  return (
    <div className="flex flex-wrap items-center gap-1" data-testid={testId}>
      {shown.map((r) => (
        <StatusBadge key={r} variant="neutral" label={labelOf(r)} />
      ))}
      {extra > 0 ? <StatusBadge variant="info" label={`+${extra}`} /> : null}
    </div>
  );
}
