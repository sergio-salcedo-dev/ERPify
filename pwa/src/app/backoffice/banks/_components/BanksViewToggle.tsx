"use client";

import { useTranslations } from "next-intl";
import { ResourceViewToggle, type ResourceView } from "@/components/erpify";

export type BanksView = ResourceView;

interface BanksViewToggleProps {
  view: BanksView;
  onViewChange: (next: BanksView) => void;
}

export function BanksViewToggle({ view, onViewChange }: Readonly<BanksViewToggleProps>) {
  const t = useTranslations("banks");
  return (
    <ResourceViewToggle
      view={view}
      onViewChange={onViewChange}
      ariaLabel={t("list.view")}
      testIdPrefix="banks-list"
    />
  );
}
