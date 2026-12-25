"use client";

import { useTranslations } from "next-intl";
import { ResourceViewToggle, type ResourceView } from "@/components/erpify";

export type UsersView = ResourceView;

interface UsersViewToggleProps {
  view: UsersView;
  onViewChange: (next: UsersView) => void;
}

export function UsersViewToggle({ view, onViewChange }: Readonly<UsersViewToggleProps>) {
  const t = useTranslations("users");
  return (
    <ResourceViewToggle
      view={view}
      onViewChange={onViewChange}
      ariaLabel={t("list.view")}
      testIdPrefix="users-list"
    />
  );
}
