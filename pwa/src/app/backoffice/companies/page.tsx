import type { Metadata } from "next";
import { EmptyState } from "@/components/erpify";
import { Can } from "@/context/shared/access/infrastructure/ui";
import { Permission } from "@/context/shared/access/domain/Permission";
import { OrganizationView } from "./_components/OrganizationView";

export const metadata: Metadata = {
  title: "My organization",
};

export default function OrganizationPage() {
  return (
    <Can
      permission={Permission.ORGANIZATION_READ}
      fallback={
        <EmptyState
          variant="permission-denied"
          heading="Access denied"
          description="You don't have permission to view the organization."
        />
      }
    >
      <OrganizationView />
    </Can>
  );
}
