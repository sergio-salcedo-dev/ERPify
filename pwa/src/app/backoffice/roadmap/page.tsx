import type { Metadata } from "next";
import { getLocale, getTranslations } from "next-intl/server";
import { Check } from "lucide-react";
import { SLOT, SlottedMessage, StatusBadge, type StatusBadgeVariant } from "@/components/erpify";
import { cn } from "@/components/cn";
import { Percentage } from "@/context/shared/number-formatter/infrastructure/ui/Percentage";
import {
  roadmapPhases,
  computeRoadmapProgress,
  moduleStatus,
  roadmapModuleAnchor,
  submoduleStatus,
  type RoadmapComplexity,
  type RoadmapModule,
  type RoadmapPhase,
  type RoadmapPriority,
  type RoadmapStatus,
} from "./_lib/roadmap";
import { roadmapWords, submoduleWords, type RoadmapWords } from "./_lib/roadmapWords";

export async function generateMetadata(): Promise<Metadata> {
  const routes = await getTranslations("routes");
  return {
    title: routes("roadmap.title"),
    description: routes("roadmap.description"),
  };
}

interface RoadmapLabels {
  status: Record<RoadmapStatus, string>;
  priority: Record<RoadmapPriority, string>;
  complexity: Record<RoadmapComplexity, string>;
}

async function roadmapLabels(): Promise<RoadmapLabels> {
  const t = await getTranslations("roadmap");
  return {
    status: {
      done: t("page.status.done"),
      "in-progress": t("page.status.inProgress"),
      planned: t("page.status.planned"),
    },
    priority: {
      critical: t("page.priority.critical"),
      high: t("page.priority.high"),
      medium: t("page.priority.medium"),
      low: t("page.priority.low"),
    },
    complexity: {
      low: t("page.complexity.low"),
      medium: t("page.complexity.medium"),
      high: t("page.complexity.high"),
    },
  };
}

const STATUS_VARIANT: Record<RoadmapStatus, StatusBadgeVariant> = {
  done: "success",
  "in-progress": "warning",
  planned: "neutral",
};

const STATUS_DOT: Record<RoadmapStatus, string> = {
  done: "bg-status-dot-success",
  "in-progress": "bg-status-dot-warning",
  planned: "bg-text-subtle",
};

function Chip({ children }: Readonly<{ children: React.ReactNode }>) {
  return (
    <span className="roadmap__chip border-border text-muted-foreground inline-flex items-center gap-1 rounded-md border px-1.5 py-0.5 text-2xs font-medium">
      {children}
    </span>
  );
}

function ProgressBar({
  percent,
  label,
  testId,
}: Readonly<{ percent: number; label: string; testId?: string }>) {
  return (
    <progress
      className="roadmap__progress-track bg-muted h-1.5 w-full appearance-none overflow-hidden rounded-full [&::-moz-progress-bar]:bg-status-dot-success [&::-webkit-progress-bar]:bg-muted [&::-webkit-progress-value]:bg-status-dot-success"
      max={100}
      value={percent}
      aria-label={label}
      data-testid={testId}
    />
  );
}

interface SpokenRoadmap {
  words: RoadmapWords;
  labels: RoadmapLabels;
}

async function ModuleCard({
  module,
  words: roadmap,
  labels,
}: Readonly<{ module: RoadmapModule } & SpokenRoadmap>) {
  const t = await getTranslations("roadmap");
  const words = roadmap.module(module);
  const Icon = module.icon;
  const status = moduleStatus(module);
  return (
    <article
      id={roadmapModuleAnchor(module.code)}
      className="roadmap__module bg-card border-border flex scroll-mt-20 flex-col gap-3 rounded-xl border p-4 shadow-sm target:ring-2 target:ring-ring"
      data-testid={`roadmap__module-${module.code}`}
    >
      <header className="roadmap__module-head flex items-start gap-3">
        <span className="roadmap__module-icon bg-muted text-muted-foreground flex size-9 flex-none items-center justify-center rounded-lg">
          <Icon className="size-4.5" aria-hidden="true" />
        </span>
        <div className="roadmap__module-title min-w-0 flex-1">
          <p className="text-muted-foreground text-2xs font-semibold tracking-wider">
            {module.code}
          </p>
          <h3 className="text-foreground text-sm font-semibold tracking-tight">{words.name}</h3>
        </div>
        <StatusBadge variant={STATUS_VARIANT[status]} label={labels.status[status]} />
      </header>

      <p className="roadmap__module-objective text-muted-foreground text-xs leading-relaxed">
        {words.objective}
      </p>

      <div className="roadmap__needs bg-muted/40 border-border flex flex-col gap-1.5 rounded-lg border p-3">
        <p className="roadmap__needs-title text-foreground text-2xs font-semibold tracking-wider uppercase">
          {t("page.needs")}
        </p>
        <ul className="roadmap__needs-list flex flex-col gap-1">
          {words.userNeeds.map((need) => (
            <li key={need} className="roadmap__need text-foreground flex items-start gap-2 text-xs">
              <Check
                className="text-status-dot-success mt-0.5 size-3.5 flex-none"
                aria-hidden="true"
              />
              <span className="min-w-0 flex-1 wrap-anywhere">{need}</span>
            </li>
          ))}
        </ul>
      </div>

      <div className="roadmap__module-meta flex flex-wrap items-center gap-1.5">
        <Chip>{t("page.chips.priority", { level: labels.priority[module.priority] })}</Chip>
        <Chip>{t("page.chips.complexity", { level: labels.complexity[module.complexity] })}</Chip>
        {module.boundedContext ? (
          <Chip>{t("page.chips.context", { name: module.boundedContext })}</Chip>
        ) : null}
        {module.dependsOn?.length ? (
          <Chip>{t("page.chips.dependsOn", { codes: module.dependsOn.join(", ") })}</Chip>
        ) : null}
      </div>

      <ul className="roadmap__submodules flex flex-col gap-1.5 pt-1">
        {module.submodules.map((submodule) => {
          const status = submoduleStatus(submodule);
          const { name, note } = submoduleWords(words, submodule.id);
          return (
            <li key={submodule.id} className="roadmap__submodule flex items-start gap-2 text-xs">
              <span
                className={cn(
                  "roadmap__submodule-dot mt-1 size-1.5 flex-none rounded-full",
                  STATUS_DOT[status],
                )}
                aria-hidden="true"
              />
              <span className="min-w-0 flex-1 wrap-anywhere">
                <span
                  className={cn(
                    "text-foreground",
                    status === "done" && "text-muted-foreground line-through",
                  )}
                >
                  {name}
                </span>
                {note ? <span className="text-muted-foreground"> — {note}</span> : null}
                <span className="sr-only"> ({labels.status[status]})</span>
              </span>
            </li>
          );
        })}
      </ul>
    </article>
  );
}

async function PhaseSection({
  phase,
  words,
  labels,
}: Readonly<{ phase: RoadmapPhase } & SpokenRoadmap>) {
  const t = await getTranslations("roadmap");
  const { label, summary } = words.phase(phase);
  const progress = computeRoadmapProgress([phase]);
  return (
    <section
      className="roadmap__phase flex flex-col gap-4"
      data-testid={`roadmap__phase-${phase.code}`}
    >
      <header className="roadmap__phase-head flex flex-col gap-2">
        <div className="flex items-baseline gap-2">
          <span className="text-muted-foreground text-sm font-semibold tracking-wider">
            {t("page.phase", { code: phase.code })}
          </span>
          <h2 className="text-foreground text-lg font-semibold tracking-tight">{label}</h2>
        </div>
        <p className="text-muted-foreground text-sm leading-relaxed">{summary}</p>
        <div className="roadmap__phase-progress flex items-center gap-3">
          <ProgressBar
            percent={progress.donePercent}
            label={t("page.phaseProgress", { code: phase.code, name: label })}
          />
          <span className="text-muted-foreground text-2xs font-medium whitespace-nowrap">
            {progress.done}/{progress.total} (<Percentage points={progress.donePercent} />)
          </span>
        </div>
      </header>

      <div className="roadmap__module-grid grid grid-cols-1 gap-4 md:grid-cols-2 xl:grid-cols-3">
        {phase.modules.map((module) => (
          <ModuleCard key={module.code} module={module} words={words} labels={labels} />
        ))}
      </div>
    </section>
  );
}

export default async function RoadmapPage() {
  const t = await getTranslations("roadmap");
  const routes = await getTranslations("routes");
  const words = await roadmapWords(await getLocale());
  const labels = await roadmapLabels();
  const overall = computeRoadmapProgress();
  return (
    <div className="roadmap flex flex-col gap-8">
      <header className="roadmap__head flex flex-col gap-4">
        <div className="flex flex-col gap-1">
          <h1
            className="text-foreground text-2xl font-semibold tracking-tight"
            data-testid="roadmap__title"
          >
            {routes("roadmap.title")}
          </h1>
          <p className="text-muted-foreground max-w-3xl text-sm leading-relaxed">
            {t("page.intro")}
          </p>
          <ul className="roadmap__status-legend text-muted-foreground max-w-3xl text-sm leading-relaxed">
            <li>
              <SlottedMessage message={t("page.statusMeaning.done", { status: SLOT })}>
                <span className="text-foreground font-medium">{labels.status.done}</span>
              </SlottedMessage>
            </li>
            <li>
              <SlottedMessage message={t("page.statusMeaning.inProgress", { status: SLOT })}>
                <span className="text-foreground font-medium">{labels.status["in-progress"]}</span>
              </SlottedMessage>
            </li>
            <li>
              <SlottedMessage message={t("page.statusMeaning.planned", { status: SLOT })}>
                <span className="text-foreground font-medium">{labels.status.planned}</span>
              </SlottedMessage>
            </li>
          </ul>
          <p className="text-muted-foreground max-w-3xl text-sm leading-relaxed">
            {t("page.complexityIntro")}
          </p>
          <ul className="roadmap__complexity-legend text-muted-foreground max-w-3xl text-sm leading-relaxed">
            <li>
              <SlottedMessage message={t("page.complexityMeaning.low", { level: SLOT })}>
                <span className="text-foreground font-medium">{labels.complexity.low}</span>
              </SlottedMessage>
            </li>
            <li>
              <SlottedMessage message={t("page.complexityMeaning.medium", { level: SLOT })}>
                <span className="text-foreground font-medium">{labels.complexity.medium}</span>
              </SlottedMessage>
            </li>
            <li>
              <SlottedMessage message={t("page.complexityMeaning.high", { level: SLOT })}>
                <span className="text-foreground font-medium">{labels.complexity.high}</span>
              </SlottedMessage>
            </li>
          </ul>
          <p className="text-muted-foreground max-w-3xl text-sm leading-relaxed">
            <SlottedMessage message={t("page.nextTask", { file: SLOT })}>
              <code className="text-foreground">roadmap.ts</code>
            </SlottedMessage>
          </p>
        </div>

        <div
          className="roadmap__overall bg-card border-border flex flex-col gap-2 rounded-xl border p-4 shadow-sm"
          data-testid="roadmap__overall"
        >
          <div className="flex flex-wrap items-center gap-3">
            <span className="text-foreground text-sm font-semibold">{t("page.overall.title")}</span>
            <StatusBadge
              variant="success"
              label={t("page.overall.done", { count: overall.done })}
            />
            <StatusBadge
              variant="warning"
              label={t("page.overall.inProgress", { count: overall.inProgress })}
            />
            <StatusBadge
              variant="neutral"
              label={t("page.overall.planned", { count: overall.planned })}
            />
            <span className="text-muted-foreground text-xs">
              {t("page.overall.total", { total: overall.total })}
            </span>
          </div>
          <div className="flex items-center gap-3">
            <ProgressBar
              percent={overall.donePercent}
              label={t("page.overall.title")}
              testId="roadmap__overall-progress"
            />
            <span className="text-muted-foreground text-2xs font-medium whitespace-nowrap">
              <Percentage points={overall.donePercent} />
            </span>
          </div>
        </div>
      </header>

      <div className="roadmap__phases flex flex-col gap-10">
        {roadmapPhases.map((phase) => (
          <PhaseSection key={phase.code} phase={phase} words={words} labels={labels} />
        ))}
      </div>
    </div>
  );
}
