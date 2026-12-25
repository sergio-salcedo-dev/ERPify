import type { Metadata } from "next";
import { useTranslations } from "next-intl";
import { getTranslations } from "next-intl/server";
import { EmptyState } from "@/components/erpify";
import { Can } from "@/context/shared/access/infrastructure/ui";
import { Permission } from "@/context/shared/access/domain/Permission";
import { UsersListView } from "./_components/UsersListView";

export async function generateMetadata(): Promise<Metadata> {
  const t = await getTranslations("routes");
  return {
    title: t("users"),
  };
}

export default function UsersListPage() {
  const copy = useTranslations("users");
  return (
    <Can
      permission={Permission.USERS_READ}
      fallback={
        <EmptyState
          variant="permission-denied"
          heading={copy("denied.title")}
          description={copy("denied.view")}
        />
      }
    >
      <UsersListView />
    </Can>
  );
}
