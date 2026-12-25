import { getTranslations } from "next-intl/server";
import type { FlowEdgeWord, FlowId, FlowNodeId, FlowStepId } from "./flows";

export interface FlowStepWords {
  /** Short, concrete title — names the real piece doing the work. */
  title: string;
  /** One or two sentences anyone can understand, using real concepts. */
  plain: string;
  /** "Behind the scenes" note with the exact technology. */
  tech: string;
}

export interface FlowNodeWords {
  /** Absent where the node is named by its product, which the data states. */
  label?: string;
  /** One short clarifier line under the label. */
  role: string;
}

export interface FlowWords {
  title: string;
  intro: string;
  diagram: {
    /** Accessible name for the SVG. */
    title: string;
    nodes: Record<FlowNodeId, FlowNodeWords>;
    edges: Record<FlowEdgeWord, string>;
  };
  steps: Record<FlowStepId, FlowStepWords>;
}

/**
 * What each flow says, in the reader's language. The voice is a developer explaining the real pieces by
 * their real names, in language a 16-year-old can follow: `plain` builds the mental model, `tech` names the
 * exact stack for whoever wants to go deeper.
 */
export async function flowWords(): Promise<Record<FlowId, FlowWords>> {
  const t = await getTranslations("flow");
  return {
    "request-lifecycle": {
      title: t("request.title"),
      intro: t("request.intro"),
      diagram: {
        title: t("request.diagram.title"),
        nodes: {
          browser: {
            label: t("request.diagram.nodes.browser.label"),
            role: t("request.diagram.nodes.browser.role"),
          },
          pwa: { role: t("request.diagram.nodes.pwa.role") },
          proxy: { role: t("request.diagram.nodes.proxy.role") },
          api: { role: t("request.diagram.nodes.api.role") },
          db: { role: t("request.diagram.nodes.db.role") },
          event: {
            label: t("request.diagram.nodes.event.label"),
            role: t("request.diagram.nodes.event.role"),
          },
          worker: { role: t("request.diagram.nodes.worker.role") },
          mercure: { role: t("request.diagram.nodes.mercure.role") },
        },
        edges: {
          queue: t("request.diagram.edges.queue"),
          publishes: t("request.diagram.edges.publishes"),
        },
      },
      steps: {
        "browser-action": {
          title: t("request.steps.browserAction.title"),
          plain: t("request.steps.browserAction.plain"),
          tech: t("request.steps.browserAction.tech"),
        },
        "http-request": {
          title: t("request.steps.httpRequest.title"),
          plain: t("request.steps.httpRequest.plain"),
          tech: t("request.steps.httpRequest.tech"),
        },
        "server-routing": {
          title: t("request.steps.serverRouting.title"),
          plain: t("request.steps.serverRouting.plain"),
          tech: t("request.steps.serverRouting.tech"),
        },
        "api-rules": {
          title: t("request.steps.apiRules.title"),
          plain: t("request.steps.apiRules.plain"),
          tech: t("request.steps.apiRules.tech"),
        },
        database: {
          title: t("request.steps.database.title"),
          plain: t("request.steps.database.plain"),
          tech: t("request.steps.database.tech"),
        },
        "domain-event": {
          title: t("request.steps.domainEvent.title"),
          plain: t("request.steps.domainEvent.plain"),
          tech: t("request.steps.domainEvent.tech"),
        },
        "queue-worker": {
          title: t("request.steps.queueWorker.title"),
          plain: t("request.steps.queueWorker.plain"),
          tech: t("request.steps.queueWorker.tech"),
        },
        realtime: {
          title: t("request.steps.realtime.title"),
          plain: t("request.steps.realtime.plain"),
          tech: t("request.steps.realtime.tech"),
        },
        response: {
          title: t("request.steps.response.title"),
          plain: t("request.steps.response.plain"),
          tech: t("request.steps.response.tech"),
        },
      },
    },
  };
}
