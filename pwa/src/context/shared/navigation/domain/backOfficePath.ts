import { Routes } from "@/context/shared/routing/domain/Routes";

export function isInBackOffice(pathname: string): boolean {
  return pathname === Routes.BACKOFFICE || pathname.startsWith(`${Routes.BACKOFFICE}/`);
}
