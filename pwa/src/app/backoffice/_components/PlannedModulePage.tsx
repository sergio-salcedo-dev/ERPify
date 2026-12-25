import Link from "next/link";
import { getLocale, getTranslations } from "next-intl/server";
import { ArrowLeft, Check, Map as MapIcon } from "lucide-react";
import { StatusBadge } from "@/components/erpify";
import { cn } from "@/components/cn";
import { buttonVariants } from "@/components/ui/button-variants";
import { Routes } from "@/context/shared/routing/domain/Routes";
import type { PlannedModule } from "@/app/backoffice/_lib/plannedModules";
import { roadmapModule, roadmapModuleAnchor } from "@/app/backoffice/roadmap/_lib/roadmap";
import { roadmapWords } from "@/app/backoffice/roadmap/_lib/roadmapWords";

const ROADMAP_PATH = `${Routes.BACKOFFICE}/roadmap`;

interface PlannedModulePageProps {
  module: PlannedModule;
  /** What the route is called: the same message as its document title. */
  heading: string;
  /** One sentence on what the module is for, shown under the heading. */
  summary?: string;
}

/**
 * The page a reserved route renders until its module is built.
 *
 * It says, in this order, the three things an operator who clicked a menu entry needs: that the
 * module does not exist yet (so nothing is broken and nothing was lost), what it will do once it
 * does (the roadmap module's user needs, read from the roadmap), and where to go instead. The
 * status is text inside a badge, never colour alone.
 */
export async function PlannedModulePage({
  module,
  heading,
  summary,
}: Readonly<PlannedModulePageProps>) {
  const t = await getTranslations("shell");
  const roadmap = module.roadmapCode === undefined ? undefined : roadmapModule(module.roadmapCode);
  const words = roadmap ? (await roadmapWords(await getLocale())).module(roadmap) : undefined;

  return (
    <div className="planned-module flex max-w-3xl flex-col gap-6" data-testid="planned-module">
      <header className="planned-module__header flex flex-col gap-2">
        <div className="planned-module__title-row flex flex-wrap items-center gap-2">
          <h1
            className="planned-module__title text-foreground text-2xl font-semibold tracking-tight"
            data-testid="planned-module__title"
          >
            {heading}
          </h1>
          <StatusBadge
            variant="neutral"
            label={t("planned.status")}
            testId="planned-module__status"
          />
        </div>
        {summary ? (
          <p className="planned-module__summary text-foreground max-w-prose text-sm">{summary}</p>
        ) : null}
        <p className="planned-module__lead text-muted-foreground max-w-prose text-sm">
          {t("planned.lead")}
        </p>
      </header>

      {roadmap && words ? (
        <section
          aria-labelledby="planned-module__needs-heading"
          className="planned-module__needs bg-card border-border flex flex-col gap-3 rounded-lg border p-4"
          data-testid="planned-module__needs"
        >
          <div className="flex flex-col gap-0.5">
            <h2
              id="planned-module__needs-heading"
              className="planned-module__needs-heading text-foreground text-sm font-semibold"
            >
              {t("planned.coverage")}
            </h2>
            <p className="planned-module__roadmap-ref text-muted-foreground text-xs">
              {t("planned.roadmapModule", { code: roadmap.code })} · {words.name}
            </p>
          </div>
          <ul className="planned-module__needs-list flex flex-col gap-1.5">
            {words.userNeeds.map((need) => (
              <li
                key={need}
                className="planned-module__need text-foreground flex items-start gap-2 text-sm"
              >
                <Check
                  className="text-muted-foreground mt-0.5 size-4 flex-none"
                  aria-hidden="true"
                />
                <span className="min-w-0 flex-1">{need}</span>
              </li>
            ))}
          </ul>
        </section>
      ) : null}

      <div className="planned-module__actions flex flex-wrap items-center gap-2">
        <Link
          href={roadmap ? `${ROADMAP_PATH}#${roadmapModuleAnchor(roadmap.code)}` : ROADMAP_PATH}
          className={cn(buttonVariants({ variant: "outline" }))}
          title={t("planned.roadmapHint")}
          aria-label={t("planned.roadmap")}
          data-testid="planned-module__roadmap-link"
        >
          <MapIcon aria-hidden="true" />
          {t("planned.roadmap")}
        </Link>
        <Link
          href={Routes.BACKOFFICE}
          className={cn(buttonVariants({ variant: "ghost" }))}
          title={t("planned.dashboardHint")}
          aria-label={t("planned.dashboard")}
          data-testid="planned-module__dashboard-link"
        >
          <ArrowLeft aria-hidden="true" />
          {t("planned.dashboard")}
        </Link>
      </div>
    </div>
  );
}
