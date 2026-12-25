import type { ReactNode } from "react";

/** This page is written in English only, whatever language the shell around it speaks. */
export default function SessionsLayout({ children }: Readonly<{ children: ReactNode }>) {
  return <div lang="en">{children}</div>;
}
