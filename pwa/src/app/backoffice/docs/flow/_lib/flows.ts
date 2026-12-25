import {
  LucideIcon,
  MousePointerClick,
  LayoutDashboard,
  DoorOpen,
  BrainCircuit,
  Database,
  Zap,
  Cog,
  RadioTower,
  CheckCircle2,
} from "lucide-react";

/**
 * The structure of the "how it works" flows shown at `/backoffice/docs/flow` ({@link DocsFlowPage}): the
 * steps, their order and the diagram. Plain data — no React — so the page stays a thin renderer. What each
 * piece says is in the `flow` catalogue, found by the ids below through `flowWords`; a product's or a
 * protocol's name is data and stays here.
 */
export type FlowTone = "brand" | "success" | "warning" | "accent";

export type FlowId = "request-lifecycle";

/**
 * Stable QA identity — the suffix of the step's `data-testid` (journey step and map jump-link). A semantic
 * slug tied to what the step *is*, so it stays fixed under reorder/insertion — never an array index
 * (test-id ADR, D2).
 */
export type FlowStepId =
  | "browser-action"
  | "http-request"
  | "server-routing"
  | "api-rules"
  | "database"
  | "domain-event"
  | "queue-worker"
  | "realtime"
  | "response";

export type FlowNodeId =
  "browser" | "pwa" | "proxy" | "api" | "db" | "event" | "worker" | "mercure";

/** The edge labels that are words; a protocol or a path is a {@link FlowDiagramEdge.label}. */
export type FlowEdgeWord = "queue" | "publishes";

export interface FlowStep {
  id: FlowStepId;
  icon: LucideIcon;
  tone: FlowTone;
}

export interface FlowDiagramNode {
  id: FlowNodeId;
  /** The product's name, where that is what the node is called. */
  label?: string;
  /** Grid column (0-based, left to right). */
  col: number;
  /** Grid row (0-based, top to bottom). */
  row: number;
  /** Part of the background (asynchronous) path — rendered dashed. */
  async?: boolean;
}

export interface FlowDiagramEdge {
  from: FlowNodeId;
  to: FlowNodeId;
  /** A protocol or a path, shown as written. */
  label?: string;
  /** What happens on this hop, in the reader's language. */
  word?: FlowEdgeWord;
  /** Request/response pair — arrowheads on both ends. */
  bidirectional?: boolean;
  /** Background (asynchronous) hop — rendered dashed. */
  async?: boolean;
}

export interface FlowDiagram {
  nodes: FlowDiagramNode[];
  edges: FlowDiagramEdge[];
}

export interface Flow {
  id: FlowId;
  diagram: FlowDiagram;
  steps: FlowStep[];
}

const requestLifecycle: Flow = {
  id: "request-lifecycle",
  diagram: {
    nodes: [
      { id: "browser", col: 0, row: 0 },
      { id: "pwa", label: "PWA (Next.js)", col: 1, row: 0 },
      { id: "proxy", label: "FrankenPHP", col: 2, row: 0 },
      { id: "api", label: "API (Symfony)", col: 3, row: 0 },
      { id: "db", label: "PostgreSQL", col: 4, row: 0 },
      { id: "event", col: 3, row: 1, async: true },
      { id: "worker", label: "Worker (Messenger)", col: 2, row: 2, async: true },
      { id: "mercure", label: "Mercure", col: 4, row: 2, async: true },
    ],
    edges: [
      { from: "browser", to: "pwa", bidirectional: true },
      { from: "pwa", to: "proxy", label: "HTTP", bidirectional: true },
      { from: "proxy", to: "api", label: "/api/*", bidirectional: true },
      { from: "api", to: "db", label: "SQL", bidirectional: true },
      { from: "api", to: "event", async: true },
      { from: "event", to: "worker", word: "queue", async: true },
      { from: "worker", to: "mercure", word: "publishes", async: true },
    ],
  },
  steps: [
    { id: "browser-action", icon: MousePointerClick, tone: "brand" },
    { id: "http-request", icon: LayoutDashboard, tone: "brand" },
    { id: "server-routing", icon: DoorOpen, tone: "accent" },
    { id: "api-rules", icon: BrainCircuit, tone: "success" },
    { id: "database", icon: Database, tone: "success" },
    { id: "domain-event", icon: Zap, tone: "warning" },
    { id: "queue-worker", icon: Cog, tone: "warning" },
    { id: "realtime", icon: RadioTower, tone: "brand" },
    { id: "response", icon: CheckCircle2, tone: "success" },
  ],
};

export const flows: Flow[] = [requestLifecycle];
