import type { ReactNode } from "react";
import { SurfaceLanguage } from "@/context/shared/i18n/infrastructure/ui/SurfaceLanguage";

/** This page is written in English only, whatever language the shell around it speaks. */
export default function DocsFlowLayout({ children }: Readonly<{ children: ReactNode }>) {
  return <SurfaceLanguage lang="en">{children}</SurfaceLanguage>;
}
