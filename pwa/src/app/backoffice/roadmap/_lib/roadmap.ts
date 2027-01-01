import {
  LucideIcon,
  Workflow,
  Inbox,
  Database,
  ShieldCheck,
  Activity,
  UsersRound,
  HeartHandshake,
  HardHat,
  Calculator,
  PackageSearch,
  Clock,
  FileStack,
  Banknote,
  Cog,
  Bell,
  Flag,
  BarChart3,
  TrendingUp,
  Webhook,
  Puzzle,
  Rocket,
  FlaskConical,
  Container,
  Languages,
  ScrollText,
  FolderArchive,
  LayoutTemplate,
  Smartphone,
  Layers,
  Scale,
  DoorOpen,
  Percent,
  Gavel,
  FileSignature,
  Construction,
  Truck,
  KeyRound,
  EyeOff,
  Images,
  ShieldAlert,
} from "lucide-react";

/**
 * Single source of truth for the product + engineering roadmap. The in-app
 * living backlog at `/backoffice/roadmap` ({@link RoadmapPage}) renders straight
 * from this data, mirroring how the sidebar is built from `backofficeMenu.ts`,
 * so the UI and the plan can never drift. Kept as plain typed data — no React,
 * no framework imports — so it stays portable (a future API/DB seed or a
 * GitHub-Projects export can consume the same shape).
 *
 * `status` is flipped EXPLICITLY, task by task, and only with evidence (code plus a test or an
 * ADR, or a closed epic in `_bmad-output/implementation-artifacts/sprint-status*.yaml`); the
 * note beside a submodule says where that evidence lives or what is still missing:
 * - `done`        — delivered and verified.
 * - `in-progress` — actively being worked on.
 * - `planned`     — not started (the default). A partly built submodule stays `planned` and
 *                   its note says what exists.
 *
 * Status is declared ONLY at the submodule level; an omitted submodule status
 * means `planned` — never an inherited optimism. A module's status is DERIVED
 * from its submodules ({@link moduleStatus}), so a module can never look more
 * advanced than the work inside it.
 *
 * No sentence is written here: a phase, a module and a submodule are named by the `roadmap` catalogue, in
 * each language, and `roadmapWords` finds their words by the `code` or `id` below.
 */
export type RoadmapStatus = "done" | "in-progress" | "planned";

export type RoadmapPriority = "critical" | "high" | "medium" | "low";

/**
 * Implementation-ease bucket, orthogonal to priority. The scale is about how
 * hard the module is to BUILD, mirroring the estimation buckets in
 * `docs/product-roadmap.md`:
 * - `low`    — CRUD without DB relations; clone the Banks template.
 * - `medium` — DB relations + business rules.
 * - `high`   — engines, integrations or interactive UI.
 * Pick the next task by priority AND ease: high priority + low complexity
 * first; a high-complexity module deserves slicing before starting.
 */
export type RoadmapComplexity = "low" | "medium" | "high";

export interface RoadmapSubmodule {
  /** Stable within its module; the segment its words sit under in the `roadmap` catalogue. */
  id: string;
  /** Defaults to `planned` when omitted — progress is always opt-in. */
  status?: RoadmapStatus;
}

export interface RoadmapModule {
  /** Stable dotted code used for cross-references and test ids, e.g. "0.1". */
  code: string;
  icon: LucideIcon;
  priority: RoadmapPriority;
  /** How hard it is to build — see {@link RoadmapComplexity}. */
  complexity: RoadmapComplexity;
  /** Bounded context this module lives in, when decided. */
  boundedContext?: string;
  /** Module codes this one depends on. */
  dependsOn?: string[];
  submodules: RoadmapSubmodule[];
}

export interface RoadmapPhase {
  /** Single-digit phase code, e.g. "0". */
  code: string;
  modules: RoadmapModule[];
}

export const roadmapPhases: RoadmapPhase[] = [
  {
    code: "0",
    modules: [
      {
        code: "0.1",
        icon: Workflow,
        priority: "critical",
        complexity: "high",
        boundedContext: "shared",
        submodules: [
          { id: "buses" },
          { id: "dispatcher", status: "done" },
          { id: "asyncJobs", status: "done" },
          { id: "retry", status: "done" },
          { id: "idempotency", status: "done" },
          { id: "versioning" },
          { id: "integrationEvents" },
          { id: "queueMaintenance", status: "done" },
          { id: "replay", status: "done" },
        ],
      },
      {
        code: "0.2",
        icon: Inbox,
        priority: "critical",
        complexity: "high",
        boundedContext: "shared",
        dependsOn: ["0.1"],
        submodules: [
          { id: "schema", status: "done" },
          { id: "writer", status: "done" },
          { id: "publisher", status: "done" },
          { id: "backoff", status: "done" },
          { id: "deduplication", status: "done" },
          { id: "serialization", status: "done" },
        ],
      },
      {
        code: "0.3",
        icon: Database,
        priority: "critical",
        complexity: "medium",
        boundedContext: "shared",
        submodules: [
          { id: "criteria", status: "done" },
          { id: "pagination", status: "done" },
          { id: "sorting", status: "done" },
          { id: "responses", status: "done" },
          { id: "dto", status: "done" },
          { id: "readModels" },
        ],
      },
      {
        code: "0.4",
        icon: ShieldCheck,
        priority: "critical",
        complexity: "high",
        boundedContext: "shared",
        submodules: [
          { id: "tenantContext", status: "done" },
          { id: "rbac", status: "done" },
          { id: "abac" },
          { id: "authentication", status: "done" },
          { id: "sessions", status: "done" },
          { id: "auditLog", status: "done" },
        ],
      },
      {
        code: "0.5",
        icon: Activity,
        priority: "high",
        complexity: "medium",
        boundedContext: "shared",
        submodules: [
          { id: "logging", status: "done" },
          { id: "correlation", status: "done" },
          { id: "sentry", status: "done" },
          { id: "metrics" },
          { id: "tracing" },
        ],
      },
      {
        code: "0.6",
        icon: Languages,
        priority: "high",
        complexity: "medium",
        boundedContext: "shared",
        submodules: [
          { id: "catalogues", status: "done" },
          { id: "detection", status: "done" },
          { id: "preference", status: "done" },
          { id: "backend", status: "done" },
          { id: "problems", status: "done" },
          { id: "formatting", status: "done" },
          { id: "coverage", status: "done" },
        ],
      },
      {
        code: "0.7",
        icon: ScrollText,
        priority: "high",
        complexity: "medium",
        boundedContext: "shared",
        dependsOn: ["0.4"],
        submodules: [
          { id: "schema", status: "done" },
          { id: "viewer", status: "done" },
          { id: "filter", status: "done" },
          { id: "timeline", status: "done" },
          { id: "tenantScope", status: "done" },
          { id: "retention" },
          { id: "export", status: "in-progress" },
          { id: "integrity" },
        ],
      },
      {
        code: "0.8",
        icon: FolderArchive,
        priority: "high",
        complexity: "high",
        boundedContext: "shared",
        submodules: [
          { id: "model", status: "done" },
          { id: "localStorage", status: "in-progress" },
          { id: "library" },
          { id: "documents", status: "in-progress" },
          { id: "abstraction" },
          { id: "optimisation" },
        ],
      },
      {
        code: "0.9",
        icon: LayoutTemplate,
        priority: "high",
        complexity: "medium",
        boundedContext: "shared",
        submodules: [
          { id: "designSystem" },
          { id: "apiClient", status: "done" },
          { id: "state" },
          { id: "offline" },
          { id: "lazyLoading" },
        ],
      },
      {
        code: "0.10",
        icon: EyeOff,
        priority: "high",
        complexity: "high",
        boundedContext: "shared",
        dependsOn: ["0.7"],
        submodules: [
          { id: "cryptoShredding", status: "done" },
          { id: "guarantees", status: "done" },
          { id: "access" },
        ],
      },
      {
        code: "0.11",
        icon: KeyRound,
        priority: "high",
        complexity: "medium",
        boundedContext: "iam",
        dependsOn: ["0.4"],
        submodules: [
          { id: "onboarding", status: "done" },
          { id: "lockout", status: "done" },
          { id: "reset", status: "done" },
          { id: "readiness", status: "done" },
          { id: "twoStep", status: "done" },
        ],
      },
      {
        code: "0.12",
        icon: Images,
        priority: "medium",
        complexity: "medium",
        boundedContext: "shared",
        dependsOn: ["0.8"],
        submodules: [
          { id: "canonical", status: "done" },
          { id: "deletion", status: "done" },
          { id: "control", status: "done" },
          { id: "consumers", status: "done" },
        ],
      },
    ],
  },
  {
    code: "1",
    modules: [
      {
        code: "1.1",
        icon: UsersRound,
        priority: "high",
        complexity: "medium",
        boundedContext: "organization",
        dependsOn: ["0.4"],
        submodules: [
          { id: "users", status: "done" },
          { id: "organizations" },
          { id: "teams" },
          { id: "roles" },
          { id: "profile", status: "in-progress" },
        ],
      },
      {
        code: "1.2",
        icon: HeartHandshake,
        priority: "high",
        complexity: "medium",
        boundedContext: "commercial",
        dependsOn: ["1.1"],
        submodules: [
          { id: "leads" },
          { id: "contacts" },
          { id: "pipeline" },
          { id: "opportunities" },
          { id: "campaigns" },
          { id: "activities" },
          { id: "notes" },
          { id: "documents" },
          { id: "scoring" },
          { id: "triggers" },
        ],
      },
      {
        code: "1.2b",
        icon: Gavel,
        priority: "high",
        complexity: "medium",
        boundedContext: "tender",
        dependsOn: ["1.2"],
        submodules: [
          { id: "registry" },
          { id: "deadlines" },
          { id: "documents" },
          { id: "decision" },
          { id: "award" },
          { id: "kanban" },
        ],
      },
      {
        code: "1.2c",
        icon: FileSignature,
        priority: "medium",
        complexity: "medium",
        boundedContext: "proposal",
        dependsOn: ["1.2", "1.4"],
        submodules: [
          { id: "documents" },
          { id: "estimate" },
          { id: "lifecycle" },
          { id: "accept" },
        ],
      },
      {
        code: "1.3",
        icon: HardHat,
        priority: "high",
        complexity: "high",
        boundedContext: "operations",
        dependsOn: ["1.1"],
        submodules: [
          { id: "projects" },
          { id: "phases" },
          { id: "chapters" },
          { id: "tasks" },
          { id: "planning" },
          { id: "progress" },
          { id: "status" },
          { id: "resources" },
        ],
      },
      {
        code: "1.3b",
        icon: Construction,
        priority: "high",
        complexity: "high",
        boundedContext: "site-operations",
        dependsOn: ["1.3"],
        submodules: [
          { id: "diary" },
          { id: "measurements" },
          { id: "certifications" },
          { id: "incidents" },
          { id: "quality" },
          { id: "safety" },
          { id: "planning" },
        ],
      },
      {
        code: "1.4",
        icon: Calculator,
        priority: "high",
        complexity: "medium",
        boundedContext: "operations",
        dependsOn: ["1.3"],
        submodules: [
          { id: "creation" },
          { id: "lines" },
          { id: "templates" },
          { id: "versions" },
          { id: "margin" },
          { id: "forecast" },
          { id: "preBid" },
        ],
      },
      {
        code: "1.5",
        icon: PackageSearch,
        priority: "high",
        complexity: "medium",
        boundedContext: "operations",
        dependsOn: ["1.3"],
        submodules: [
          { id: "suppliers" },
          { id: "orders" },
          { id: "materials" },
          { id: "locations" },
          { id: "movements" },
          { id: "reservations" },
          { id: "reorder" },
        ],
      },
      {
        code: "1.6",
        icon: Layers,
        priority: "medium",
        complexity: "high",
        boundedContext: "operations",
        dependsOn: ["1.4"],
        submodules: [
          { id: "layers" },
          { id: "components" },
          { id: "cost" },
          { id: "productivity" },
          { id: "pricing" },
          { id: "output" },
        ],
      },
    ],
  },
  {
    code: "2",
    modules: [
      {
        code: "2.1",
        icon: Clock,
        priority: "medium",
        complexity: "medium",
        boundedContext: "operations",
        dependsOn: ["1.3"],
        submodules: [
          { id: "employees" },
          { id: "subcontractors" },
          { id: "logs" },
          { id: "time" },
          { id: "scheduling" },
          { id: "cost" },
        ],
      },
      {
        code: "2.2",
        icon: FileStack,
        priority: "medium",
        complexity: "medium",
        boundedContext: "shared",
        dependsOn: ["0.4", "0.8"],
        submodules: [
          { id: "linked" },
          { id: "templates" },
          { id: "permissions" },
          { id: "signatures" },
          { id: "licences" },
          { id: "audit" },
        ],
      },
      {
        code: "2.3",
        icon: Banknote,
        priority: "high",
        complexity: "high",
        boundedContext: "backoffice",
        dependsOn: ["1.4"],
        submodules: [
          { id: "banks", status: "done" },
          { id: "invoices" },
          { id: "payments" },
          { id: "certifications" },
          { id: "reconciliation" },
          { id: "journal" },
          { id: "cashFlow" },
          { id: "costs" },
          { id: "tax" },
          { id: "reporting" },
        ],
      },
      {
        code: "2.4",
        icon: Smartphone,
        priority: "high",
        complexity: "high",
        boundedContext: "operations",
        dependsOn: ["0.9", "1.3"],
        submodules: [
          { id: "logs" },
          { id: "photos" },
          { id: "offline" },
          { id: "approvals" },
          { id: "measurements" },
        ],
      },
      {
        code: "2.5",
        icon: Scale,
        priority: "high",
        complexity: "high",
        boundedContext: "cost-allocation",
        dependsOn: ["1.3", "2.3"],
        submodules: [
          { id: "centres" },
          { id: "drivers" },
          { id: "rules" },
          { id: "runs" },
          { id: "overhead" },
          { id: "trail" },
        ],
      },
      {
        code: "2.6",
        icon: DoorOpen,
        priority: "high",
        complexity: "high",
        boundedContext: "portals",
        dependsOn: ["0.4", "1.2", "2.1", "2.3"],
        submodules: [
          { id: "shell" },
          { id: "client" },
          { id: "supplier" },
          { id: "subcontractor" },
          { id: "employee" },
          { id: "invitations" },
        ],
      },
      {
        code: "2.7",
        icon: Percent,
        priority: "medium",
        complexity: "high",
        boundedContext: "commissions",
        dependsOn: ["1.2", "2.3"],
        submodules: [
          { id: "plans" },
          { id: "beneficiaries" },
          { id: "triggers" },
          { id: "accrual" },
          { id: "statements" },
        ],
      },
      {
        code: "2.8",
        icon: Truck,
        priority: "medium",
        complexity: "medium",
        boundedContext: "resources",
        dependsOn: ["1.3"],
        submodules: [
          { id: "machinery" },
          { id: "vehicles" },
          { id: "assignments" },
          { id: "rate" },
          { id: "maintenance" },
        ],
      },
    ],
  },
  {
    code: "3",
    modules: [
      {
        code: "3.1",
        icon: Cog,
        priority: "high",
        complexity: "high",
        boundedContext: "shared",
        dependsOn: ["0.1"],
        submodules: [
          { id: "triggers" },
          { id: "rules" },
          { id: "workflows" },
          { id: "actions" },
          { id: "compensation" },
          { id: "builder" },
          { id: "generation" },
          { id: "synchronisation" },
          { id: "capture" },
          { id: "purchasing" },
          { id: "autopilot" },
        ],
      },
      {
        code: "3.2",
        icon: Bell,
        priority: "medium",
        complexity: "medium",
        boundedContext: "shared",
        dependsOn: ["0.1"],
        submodules: [
          { id: "centre" },
          { id: "email" },
          { id: "subscriptions" },
          { id: "preferences" },
          { id: "push" },
          { id: "realtime", status: "done" },
        ],
      },
      {
        code: "3.3",
        icon: Flag,
        priority: "low",
        complexity: "medium",
        boundedContext: "shared",
        dependsOn: ["0.4"],
        submodules: [
          { id: "registry" },
          { id: "tenant" },
          { id: "user" },
          { id: "rollout" },
          { id: "abTesting" },
        ],
      },
    ],
  },
  {
    code: "4",
    modules: [
      {
        code: "4.1",
        icon: BarChart3,
        priority: "medium",
        complexity: "high",
        boundedContext: "backoffice",
        dependsOn: ["2.3"],
        submodules: [
          { id: "kpis" },
          { id: "projectDashboards" },
          { id: "financialDashboards" },
          { id: "export" },
          { id: "aggregation" },
        ],
      },
      {
        code: "4.2",
        icon: TrendingUp,
        priority: "low",
        complexity: "high",
        boundedContext: "backoffice",
        dependsOn: ["4.1"],
        submodules: [
          { id: "deviation" },
          { id: "profitability" },
          { id: "forecasting" },
          { id: "prediction" },
          { id: "bottlenecks" },
        ],
      },
    ],
  },
  {
    code: "5",
    modules: [
      {
        code: "5.1",
        icon: Webhook,
        priority: "low",
        complexity: "high",
        boundedContext: "shared",
        dependsOn: ["0.1"],
        submodules: [
          { id: "webhooks" },
          { id: "gateway" },
          { id: "connectors" },
          { id: "pipelines" },
          { id: "eventBus" },
        ],
      },
      {
        code: "5.2",
        icon: Puzzle,
        priority: "low",
        complexity: "high",
        boundedContext: "shared",
        dependsOn: ["3.3"],
        submodules: [{ id: "registry" }, { id: "toggle" }, { id: "hooks" }, { id: "api" }],
      },
    ],
  },
  {
    code: "6",
    modules: [
      {
        code: "6.1",
        icon: Rocket,
        priority: "high",
        complexity: "medium",
        boundedContext: "shared",
        submodules: [
          { id: "actions", status: "done" },
          { id: "promotion" },
          { id: "migrations" },
          { id: "rollback" },
          { id: "artifacts" },
        ],
      },
      {
        code: "6.2",
        icon: FlaskConical,
        priority: "high",
        complexity: "medium",
        boundedContext: "shared",
        submodules: [
          { id: "behat", status: "done" },
          { id: "contract", status: "done" },
          { id: "integration", status: "done" },
          { id: "eventTesting", status: "done" },
          { id: "factories" },
        ],
      },
      {
        code: "6.3",
        icon: Container,
        priority: "medium",
        complexity: "medium",
        boundedContext: "shared",
        submodules: [
          { id: "compose", status: "done" },
          { id: "iac" },
          { id: "blueGreen" },
          { id: "workers" },
        ],
      },
      {
        code: "6.4",
        icon: ShieldAlert,
        priority: "high",
        complexity: "medium",
        boundedContext: "shared",
        submodules: [
          { id: "dependencies", status: "done" },
          { id: "staticAnalysis", status: "done" },
          { id: "gates", status: "done" },
          { id: "risks", status: "done" },
          { id: "backup", status: "done" },
          { id: "images" },
        ],
      },
    ],
  },
];

/** Tally of submodules by effective status across the whole roadmap. */
export interface RoadmapProgress {
  done: number;
  inProgress: number;
  planned: number;
  total: number;
  /** Percentage of submodules that are `done`, rounded to an integer. */
  donePercent: number;
}

/** Resolve a submodule's effective status (`planned` unless declared). */
export function submoduleStatus(submodule: RoadmapSubmodule): RoadmapStatus {
  return submodule.status ?? "planned";
}

/**
 * Derive a module's status from its submodules: `done` only when every
 * submodule is done, `in-progress` as soon as any work exists, `planned`
 * otherwise. Declared nowhere — a module can never outrun its submodules.
 */
export function moduleStatus(module: RoadmapModule): RoadmapStatus {
  const statuses = module.submodules.map(submoduleStatus);
  if (statuses.length > 0 && statuses.every((status) => status === "done")) return "done";
  if (statuses.some((status) => status !== "planned")) return "in-progress";
  return "planned";
}

/** Compute progress over an arbitrary slice of phases (defaults to all). */
export function computeRoadmapProgress(phases: RoadmapPhase[] = roadmapPhases): RoadmapProgress {
  let done = 0;
  let inProgress = 0;
  let planned = 0;
  for (const phase of phases) {
    for (const mod of phase.modules) {
      for (const submodule of mod.submodules) {
        const status = submoduleStatus(submodule);
        if (status === "done") done += 1;
        else if (status === "in-progress") inProgress += 1;
        else planned += 1;
      }
    }
  }
  const total = done + inProgress + planned;
  const donePercent = total === 0 ? 0 : Math.round((done / total) * 100);
  return { done, inProgress, planned, total, donePercent };
}

/** The module with this dotted code, or `undefined` when no phase declares it. */
export function roadmapModule(
  code: string,
  phases: RoadmapPhase[] = roadmapPhases,
): RoadmapModule | undefined {
  return phases.flatMap((phase) => phase.modules).find((mod) => mod.code === code);
}

/**
 * The fragment a module's card on the roadmap page answers to, so another surface can link
 * straight to it. Dots become dashes: `#module-1.2c` is a valid fragment, but the same string as
 * a CSS selector would read `.2c` as a class.
 */
export function roadmapModuleAnchor(code: string): string {
  return `roadmap-module-${code.replaceAll(".", "-")}`;
}
