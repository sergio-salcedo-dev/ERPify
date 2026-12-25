import type { Metadata } from "next";
import { getTranslations } from "next-intl/server";
import { Check } from "lucide-react";
import { StatusBadge, type StatusBadgeVariant } from "@/components/erpify";
import { cn } from "@/components/cn";
import { Locale } from "@/context/shared/i18n/domain/Locale";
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
import { roadmapWords, type RoadmapModuleWords } from "./_lib/roadmapWords";

export async function generateMetadata(): Promise<Metadata> {
  const t = await getTranslations("routes");
  return {
    title: t("roadmap.title"),
    description: t("roadmap.description"),
  };
}

const STATUS_LABEL: Record<RoadmapStatus, string> = {
  done: "Done",
  "in-progress": "In progress",
  planned: "Planned",
};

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

const PRIORITY_LABEL: Record<RoadmapPriority, string> = {
  critical: "Critical",
  high: "High",
  medium: "Medium",
  low: "Low",
};

const COMPLEXITY_LABEL: Record<RoadmapComplexity, string> = {
  low: "Low",
  medium: "Medium",
  high: "High",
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

function ModuleCard({
  module,
  words,
}: Readonly<{ module: RoadmapModule; words: RoadmapModuleWords }>) {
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
        <StatusBadge variant={STATUS_VARIANT[status]} label={STATUS_LABEL[status]} />
      </header>

      <p className="roadmap__module-objective text-muted-foreground text-xs leading-relaxed">
        {module.objective}
      </p>

      <div className="roadmap__needs bg-muted/40 border-border flex flex-col gap-1.5 rounded-lg border p-3">
        <p className="roadmap__needs-title text-foreground text-2xs font-semibold tracking-wider uppercase">
          Needs it covers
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
        <Chip>Priority: {PRIORITY_LABEL[module.priority]}</Chip>
        <Chip>Complexity: {COMPLEXITY_LABEL[module.complexity]}</Chip>
        {module.boundedContext ? <Chip>Context: {module.boundedContext}</Chip> : null}
        {module.dependsOn?.length ? <Chip>Depends on: {module.dependsOn.join(", ")}</Chip> : null}
      </div>

      <ul className="roadmap__submodules flex flex-col gap-1.5 pt-1">
        {module.submodules.map((submodule) => {
          const status = submoduleStatus(submodule);
          return (
            <li key={submodule.name} className="roadmap__submodule flex items-start gap-2 text-xs">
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
                  {submodule.name}
                </span>
                {submodule.note ? (
                  <span className="text-muted-foreground"> — {submodule.note}</span>
                ) : null}
                <span className="sr-only"> ({STATUS_LABEL[status]})</span>
              </span>
            </li>
          );
        })}
      </ul>
    </article>
  );
}

function PhaseSection({
  phase,
  wordsOf,
}: Readonly<{ phase: RoadmapPhase; wordsOf: (module: RoadmapModule) => RoadmapModuleWords }>) {
  const progress = computeRoadmapProgress([phase]);
  return (
    <section
      className="roadmap__phase flex flex-col gap-4"
      data-testid={`roadmap__phase-${phase.code}`}
    >
      <header className="roadmap__phase-head flex flex-col gap-2">
        <div className="flex items-baseline gap-2">
          <span className="text-muted-foreground text-sm font-semibold tracking-wider">
            Phase {phase.code}
          </span>
          <h2 className="text-foreground text-lg font-semibold tracking-tight">{phase.label}</h2>
        </div>
        <p className="text-muted-foreground text-sm leading-relaxed">{phase.summary}</p>
        <div className="roadmap__phase-progress flex items-center gap-3">
          <ProgressBar
            percent={progress.donePercent}
            label={`Phase ${phase.code} progress: ${phase.label}`}
          />
          <span className="text-muted-foreground text-2xs font-medium whitespace-nowrap">
            {progress.done}/{progress.total} (<Percentage points={progress.donePercent} />)
          </span>
        </div>
      </header>

      <div className="roadmap__module-grid grid grid-cols-1 gap-4 md:grid-cols-2 xl:grid-cols-3">
        {phase.modules.map((module) => (
          <ModuleCard key={module.code} module={module} words={wordsOf(module)} />
        ))}
      </div>
    </section>
  );
}

export default async function RoadmapPage() {
  const wordsOf = await roadmapWords(Locale.EN);
  const overall = computeRoadmapProgress();
  return (
    <div className="roadmap flex flex-col gap-8">
      <header className="roadmap__head flex flex-col gap-4">
        <div className="flex flex-col gap-1">
          <h1
            className="text-foreground text-2xl font-semibold tracking-tight"
            data-testid="roadmap__title"
          >
            Product Roadmap
          </h1>
          <p className="text-muted-foreground max-w-3xl text-sm leading-relaxed">
            A living product + engineering backlog, by phase and module. Status is marked task by
            task, as each piece is closed and verified:
          </p>
          <ul className="roadmap__status-legend text-muted-foreground max-w-3xl text-sm leading-relaxed">
            <li>
              <span className="text-foreground font-medium">Done</span> = delivered and verified
            </li>
            <li>
              <span className="text-foreground font-medium">In progress</span> = being worked on
            </li>
            <li>
              <span className="text-foreground font-medium">Planned</span> = not started
            </li>
          </ul>
          <p className="text-muted-foreground max-w-3xl text-sm leading-relaxed">
            Complexity measures how easy something is to implement, not how important it is:
          </p>
          <ul className="roadmap__complexity-legend text-muted-foreground max-w-3xl text-sm leading-relaxed">
            <li>
              <span className="text-foreground font-medium">Low</span> = CRUD with no DB relations
              (trace the Banks template)
            </li>
            <li>
              <span className="text-foreground font-medium">Medium</span> = DB relations + business
              rules
            </li>
            <li>
              <span className="text-foreground font-medium">High</span> = engines, integrations or
              interactive UI
            </li>
          </ul>
          <p className="text-muted-foreground max-w-3xl text-sm leading-relaxed">
            To pick the next task: high priority + low complexity first. Source of truth:{" "}
            <code className="text-foreground">roadmap.ts</code>.
          </p>
        </div>

        <div
          className="roadmap__overall bg-card border-border flex flex-col gap-2 rounded-xl border p-4 shadow-sm"
          data-testid="roadmap__overall"
        >
          <div className="flex flex-wrap items-center gap-3">
            <span className="text-foreground text-sm font-semibold">Overall progress</span>
            <StatusBadge variant="success" label={`${overall.done} done`} />
            <StatusBadge variant="warning" label={`${overall.inProgress} in progress`} />
            <StatusBadge variant="neutral" label={`${overall.planned} planned`} />
            <span className="text-muted-foreground text-xs">of {overall.total} submodules</span>
          </div>
          <div className="flex items-center gap-3">
            <ProgressBar
              percent={overall.donePercent}
              label="Overall progress"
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
          <PhaseSection key={phase.code} phase={phase} wordsOf={wordsOf} />
        ))}
      </div>
    </div>
  );
}
