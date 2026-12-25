import type { ReactNode } from "react";
import { SurfaceLanguage } from "@/context/shared/i18n/infrastructure/ui/SurfaceLanguage";

/** These pages are written in English only, whatever language the shell around them speaks. */
export default function DocumentsLayout({ children }: Readonly<{ children: ReactNode }>) {
  return <SurfaceLanguage lang="en">{children}</SurfaceLanguage>;
}
