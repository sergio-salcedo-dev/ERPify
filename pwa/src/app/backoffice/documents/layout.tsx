import type { ReactNode } from "react";

/** These pages are written in English only, whatever language the shell around them speaks. */
export default function DocumentsLayout({ children }: Readonly<{ children: ReactNode }>) {
  return <div lang="en">{children}</div>;
}
