import type { Metadata } from "next";
import { useTranslations } from "next-intl";
import { getTranslations } from "next-intl/server";
import { Suspense } from "react";
import { EmptyState } from "@/components/erpify";
import { Can } from "@/context/shared/access/infrastructure/ui";
import { Permission } from "@/context/shared/access/domain/Permission";
import { DocumentPreviewView } from "./_components/DocumentPreviewView";

export async function generateMetadata(): Promise<Metadata> {
  const t = await getTranslations("routes");
  return {
    title: t("documentPreview"),
  };
}

export default function DocumentPreviewPage() {
  const documents = useTranslations("documents");
  return (
    <Can
      permission={Permission.DOCUMENT_DOWNLOAD}
      fallback={
        <EmptyState
          variant="permission-denied"
          heading={documents("denied.title")}
          description={documents("denied.view")}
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
