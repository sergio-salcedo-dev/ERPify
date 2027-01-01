import type { LucideIcon } from "lucide-react";
import { useTranslations } from "next-intl";
import { NavEntryLink, SoonMarker } from "@/components/erpify";
import type { NavAction } from "@/app/backoffice/_lib/backofficeMenu";

interface MobileNavLeaf {
  name: string;
  path: string;
  icon?: LucideIcon;
  testId?: string;
  action?: NavAction;
  isBusy?: boolean;
  isActive?: boolean;
  isPlanned?: boolean;
}

interface MobileNavEntryProps {
  name: string;
  path: string;
  icon: LucideIcon;
  testId?: string;
  isActive: boolean;
  isPlanned?: boolean;
  subItems?: readonly MobileNavLeaf[];
  onNavigate: (path: string, action?: NavAction) => void;
}

/**
 * One entry of the mobile drawer: the parent navigates and its leaves are listed under it, so there
 * is nothing to toggle. Active and planned states are decided by the layout, the same way the
 * desktop sidebar receives them, so the two surfaces light the same entry for the same route.
 *
 * A parent whose every leaf is planned lists none of them: on a phone the drawer is one long
 * column, and listing two dozen "Soon" leaves pushed the working modules below several screens of
 * them. The parent still opens its planned page, and "Go to" still finds each leaf by name. It is
 * also the current entry then, because no leaf is on screen to be it.
 */
export function MobileNavEntry({
  name,
  path,
  icon: Icon,
  testId,
  isActive,
  isPlanned,
  subItems,
  onNavigate,
}: Readonly<MobileNavEntryProps>) {
  const t = useTranslations("components");
  const leaves = isPlanned ? [] : (subItems ?? []);
  const hasActiveLeaf = leaves.some((leaf) => leaf.isActive);
  return (
    <div className="bo-layout__sidebar-mobile-item-wrapper">
      <NavEntryLink
        href={path}
        onNavigate={() => onNavigate(path)}
        title={isPlanned ? t("soon.title", { name }) : name}
        isCurrent={isActive && !hasActiveLeaf}
        testId={testId ? `${testId}--mobile` : undefined}
        className={`bo-layout__sidebar-mobile-link w-full flex items-center gap-3 p-3 rounded-md font-semibold transition-all ${
          isActive ? "bg-primary/15 text-primary" : "text-muted-foreground hover:bg-accent"
        }`}
      >
        <Icon className="w-5 h-5 shrink-0" aria-hidden />
        <span className="text-sm line-clamp-2 text-left">{name}</span>
        {isPlanned ? <SoonMarker className="bo-layout__mobile-soon" /> : null}
      </NavEntryLink>
      {leaves.length > 0 ? (
        <div className="ml-8 mt-1 space-y-1">
          {leaves.map((subItem) => (
            <NavEntryLink
              key={subItem.testId ?? subItem.path}
              href={subItem.path}
              onNavigate={() => onNavigate(subItem.path, subItem.action)}
              isAction={subItem.action !== undefined}
              isBusy={subItem.isBusy}
              title={subItem.isPlanned ? t("soon.title", { name: subItem.name }) : subItem.name}
              isCurrent={subItem.isActive}
              testId={subItem.testId ? `${subItem.testId}--mobile` : undefined}
              className={`w-full flex items-center gap-2.5 p-2 any-pointer-coarse:min-h-11 rounded-md text-xs font-semibold transition-all ${
                subItem.isActive
                  ? "text-primary bg-primary/10"
                  : "text-muted-foreground hover:bg-accent"
              }`}
            >
              {subItem.icon && <subItem.icon className="w-3.5 h-3.5 shrink-0" aria-hidden />}
              <span className="line-clamp-2 text-left">{subItem.name}</span>
              {subItem.isPlanned ? <SoonMarker className="bo-layout__mobile-soon" /> : null}
            </NavEntryLink>
          ))}
        </div>
      ) : null}
    </div>
  );
}
