import type { Metadata } from "next";
import { Suspense } from "react";
import { EmptyState } from "@/components/erpify";
import { Can } from "@/context/shared/access/infrastructure/ui";
import { Permission } from "@/context/shared/access/domain/Permission";
import { DocumentPreviewView } from "./_components/DocumentPreviewView";

export const metadata: Metadata = {
  title: "Document preview",
};

export default function DocumentPreviewPage() {
  return (
    <Can
      permission={Permission.DOCUMENT_DOWNLOAD}
      fallback={
        <EmptyState
          variant="permission-denied"
          heading="Access denied"
          description="You don't have permission to view documents."
        />
      }
    >
      {/* The view reads `?page=`, which suspends during prerendering. */}
      <Suspense fallback={null}>
        <DocumentPreviewView />
      </Suspense>
    </Can>
  );
}
