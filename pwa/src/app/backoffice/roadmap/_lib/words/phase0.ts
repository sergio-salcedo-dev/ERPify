import { getTranslations } from "next-intl/server";
import type { Locale } from "@/context/shared/i18n/domain/Locale";
import type { RoadmapPhaseCopy } from "./roadmapCopy";

export async function phase0Words(locale: Locale): Promise<RoadmapPhaseCopy> {
  const t = await getTranslations({ locale, namespace: "roadmap" });
  return {
    label: t("phases.platform.label"),
    summary: t("phases.platform.summary"),
    modules: {
      "0.1": {
        name: t("modules.events.name"),
        objective: t("modules.events.objective"),
        userNeeds: [
          t("modules.events.needs.effects"),
          t("modules.events.needs.nothingLost"),
          t("modules.events.needs.responsive"),
        ],
        submodules: {
          buses: {
            name: t("modules.events.submodules.buses.name"),
            note: t("modules.events.submodules.buses.note"),
          },
          dispatcher: {
            name: t("modules.events.submodules.dispatcher.name"),
            note: t("modules.events.submodules.dispatcher.note"),
          },
          asyncJobs: {
            name: t("modules.events.submodules.asyncJobs.name"),
            note: t("modules.events.submodules.asyncJobs.note"),
          },
          retry: {
            name: t("modules.events.submodules.retry.name"),
            note: t("modules.events.submodules.retry.note"),
          },
          idempotency: {
            name: t("modules.events.submodules.idempotency.name"),
            note: t("modules.events.submodules.idempotency.note"),
          },
          versioning: {
            name: t("modules.events.submodules.versioning.name"),
            note: t("modules.events.submodules.versioning.note"),
          },
          integrationEvents: { name: t("modules.events.submodules.integrationEvents.name") },
          queueMaintenance: {
            name: t("modules.events.submodules.queueMaintenance.name"),
            note: t("modules.events.submodules.queueMaintenance.note"),
          },
          replay: {
            name: t("modules.events.submodules.replay.name"),
            note: t("modules.events.submodules.replay.note"),
          },
        },
      },
      "0.2": {
        name: t("modules.outbox.name"),
        objective: t("modules.outbox.objective"),
        userNeeds: [t("modules.outbox.needs.consistent"), t("modules.outbox.needs.noDuplicates")],
        submodules: {
          schema: {
            name: t("modules.outbox.submodules.schema.name"),
            note: t("modules.outbox.submodules.schema.note"),
          },
          writer: {
            name: t("modules.outbox.submodules.writer.name"),
            note: t("modules.outbox.submodules.writer.note"),
          },
          publisher: { name: t("modules.outbox.submodules.publisher.name") },
          backoff: {
            name: t("modules.outbox.submodules.backoff.name"),
            note: t("modules.outbox.submodules.backoff.note"),
          },
          deduplication: {
            name: t("modules.outbox.submodules.deduplication.name"),
            note: t("modules.outbox.submodules.deduplication.note"),
          },
          serialization: {
            name: t("modules.outbox.submodules.serialization.name"),
            note: t("modules.outbox.submodules.serialization.note"),
          },
        },
      },
      "0.3": {
        name: t("modules.api.name"),
        objective: t("modules.api.objective"),
        userNeeds: [
          t("modules.api.needs.search"),
          t("modules.api.needs.largeLists"),
          t("modules.api.needs.errors"),
        ],
        submodules: {
          criteria: {
            name: t("modules.api.submodules.criteria.name"),
            note: t("modules.api.submodules.criteria.note"),
          },
          pagination: {
            name: t("modules.api.submodules.pagination.name"),
            note: t("modules.api.submodules.pagination.note"),
          },
          sorting: {
            name: t("modules.api.submodules.sorting.name"),
            note: t("modules.api.submodules.sorting.note"),
          },
          responses: {
            name: t("modules.api.submodules.responses.name"),
            note: t("modules.api.submodules.responses.note"),
          },
          dto: {
            name: t("modules.api.submodules.dto.name"),
            note: t("modules.api.submodules.dto.note"),
          },
          readModels: {
            name: t("modules.api.submodules.readModels.name"),
            note: t("modules.api.submodules.readModels.note"),
          },
        },
      },
      "0.4": {
        name: t("modules.security.name"),
        objective: t("modules.security.objective"),
        userNeeds: [
          t("modules.security.needs.signIn"),
          t("modules.security.needs.isolation"),
          t("modules.security.needs.roles"),
        ],
        submodules: {
          tenantContext: {
            name: t("modules.security.submodules.tenantContext.name"),
            note: t("modules.security.submodules.tenantContext.note"),
          },
          rbac: {
            name: t("modules.security.submodules.rbac.name"),
            note: t("modules.security.submodules.rbac.note"),
          },
          abac: { name: t("modules.security.submodules.abac.name") },
          authentication: {
            name: t("modules.security.submodules.authentication.name"),
            note: t("modules.security.submodules.authentication.note"),
          },
          sessions: {
            name: t("modules.security.submodules.sessions.name"),
            note: t("modules.security.submodules.sessions.note"),
          },
          auditLog: {
            name: t("modules.security.submodules.auditLog.name"),
            note: t("modules.security.submodules.auditLog.note"),
          },
        },
      },
      "0.5": {
        name: t("modules.observability.name"),
        objective: t("modules.observability.objective"),
        userNeeds: [
          t("modules.observability.needs.detected"),
          t("modules.observability.needs.traceable"),
        ],
        submodules: {
          logging: {
            name: t("modules.observability.submodules.logging.name"),
            note: t("modules.observability.submodules.logging.note"),
          },
          correlation: {
            name: t("modules.observability.submodules.correlation.name"),
            note: t("modules.observability.submodules.correlation.note"),
          },
          sentry: { name: t("modules.observability.submodules.sentry.name") },
          metrics: { name: t("modules.observability.submodules.metrics.name") },
          tracing: { name: t("modules.observability.submodules.tracing.name") },
        },
      },
      "0.6": {
        name: t("modules.i18n.name"),
        objective: t("modules.i18n.objective"),
        userNeeds: [
          t("modules.i18n.needs.language"),
          t("modules.i18n.needs.formats"),
          t("modules.i18n.needs.messages"),
        ],
        submodules: {
          catalogues: {
            name: t("modules.i18n.submodules.catalogues.name"),
            note: t("modules.i18n.submodules.catalogues.note"),
          },
          detection: {
            name: t("modules.i18n.submodules.detection.name"),
            note: t("modules.i18n.submodules.detection.note"),
          },
          preference: {
            name: t("modules.i18n.submodules.preference.name"),
            note: t("modules.i18n.submodules.preference.note"),
          },
          backend: {
            name: t("modules.i18n.submodules.backend.name"),
            note: t("modules.i18n.submodules.backend.note"),
          },
          problems: {
            name: t("modules.i18n.submodules.problems.name"),
            note: t("modules.i18n.submodules.problems.note"),
          },
          formatting: {
            name: t("modules.i18n.submodules.formatting.name"),
            note: t("modules.i18n.submodules.formatting.note"),
          },
          coverage: {
            name: t("modules.i18n.submodules.coverage.name"),
            note: t("modules.i18n.submodules.coverage.note"),
          },
        },
      },
      "0.7": {
        name: t("modules.audit.name"),
        objective: t("modules.audit.objective"),
        userNeeds: [
          t("modules.audit.needs.who"),
          t("modules.audit.needs.history"),
          t("modules.audit.needs.export"),
        ],
        submodules: {
          schema: { name: t("modules.audit.submodules.schema.name") },
          viewer: { name: t("modules.audit.submodules.viewer.name") },
          filter: { name: t("modules.audit.submodules.filter.name") },
          timeline: {
            name: t("modules.audit.submodules.timeline.name"),
            note: t("modules.audit.submodules.timeline.note"),
          },
          tenantScope: { name: t("modules.audit.submodules.tenantScope.name") },
          retention: {
            name: t("modules.audit.submodules.retention.name"),
            note: t("modules.audit.submodules.retention.note"),
          },
          export: { name: t("modules.audit.submodules.export.name") },
          integrity: {
            name: t("modules.audit.submodules.integrity.name"),
            note: t("modules.audit.submodules.integrity.note"),
          },
        },
      },
      "0.8": {
        name: t("modules.media.name"),
        objective: t("modules.media.objective"),
        userNeeds: [
          t("modules.media.needs.attach"),
          t("modules.media.needs.reuse"),
          t("modules.media.needs.versions"),
          t("modules.media.needs.download"),
        ],
        submodules: {
          model: {
            name: t("modules.media.submodules.model.name"),
            note: t("modules.media.submodules.model.note"),
          },
          localStorage: {
            name: t("modules.media.submodules.localStorage.name"),
            note: t("modules.media.submodules.localStorage.note"),
          },
          library: { name: t("modules.media.submodules.library.name") },
          documents: {
            name: t("modules.media.submodules.documents.name"),
            note: t("modules.media.submodules.documents.note"),
          },
          abstraction: {
            name: t("modules.media.submodules.abstraction.name"),
            note: t("modules.media.submodules.abstraction.note"),
          },
          optimisation: {
            name: t("modules.media.submodules.optimisation.name"),
            note: t("modules.media.submodules.optimisation.note"),
          },
        },
      },
      "0.9": {
        name: t("modules.frontend.name"),
        objective: t("modules.frontend.objective"),
        userNeeds: [
          t("modules.frontend.needs.consistent"),
          t("modules.frontend.needs.fast"),
          t("modules.frontend.needs.offline"),
        ],
        submodules: {
          designSystem: {
            name: t("modules.frontend.submodules.designSystem.name"),
            note: t("modules.frontend.submodules.designSystem.note"),
          },
          apiClient: {
            name: t("modules.frontend.submodules.apiClient.name"),
            note: t("modules.frontend.submodules.apiClient.note"),
          },
          state: {
            name: t("modules.frontend.submodules.state.name"),
            note: t("modules.frontend.submodules.state.note"),
          },
          offline: { name: t("modules.frontend.submodules.offline.name") },
          lazyLoading: { name: t("modules.frontend.submodules.lazyLoading.name") },
        },
      },
      "0.10": {
        name: t("modules.privacy.name"),
        objective: t("modules.privacy.objective"),
        userNeeds: [t("modules.privacy.needs.erase"), t("modules.privacy.needs.noLeftovers")],
        submodules: {
          cryptoShredding: {
            name: t("modules.privacy.submodules.cryptoShredding.name"),
            note: t("modules.privacy.submodules.cryptoShredding.note"),
          },
          guarantees: {
            name: t("modules.privacy.submodules.guarantees.name"),
            note: t("modules.privacy.submodules.guarantees.note"),
          },
          access: { name: t("modules.privacy.submodules.access.name") },
        },
      },
      "0.11": {
        name: t("modules.authentication.name"),
        objective: t("modules.authentication.objective"),
        userNeeds: [
          t("modules.authentication.needs.recover"),
          t("modules.authentication.needs.abuse"),
        ],
        submodules: {
          onboarding: {
            name: t("modules.authentication.submodules.onboarding.name"),
            note: t("modules.authentication.submodules.onboarding.note"),
          },
          lockout: { name: t("modules.authentication.submodules.lockout.name") },
          reset: {
            name: t("modules.authentication.submodules.reset.name"),
            note: t("modules.authentication.submodules.reset.note"),
          },
          readiness: {
            name: t("modules.authentication.submodules.readiness.name"),
            note: t("modules.authentication.submodules.readiness.note"),
          },
          twoStep: {
            name: t("modules.authentication.submodules.twoStep.name"),
            note: t("modules.authentication.submodules.twoStep.note"),
          },
        },
      },
      "0.12": {
        name: t("modules.images.name"),
        objective: t("modules.images.objective"),
        userNeeds: [t("modules.images.needs.attach"), t("modules.images.needs.remove")],
        submodules: {
          canonical: {
            name: t("modules.images.submodules.canonical.name"),
            note: t("modules.images.submodules.canonical.note"),
          },
          deletion: {
            name: t("modules.images.submodules.deletion.name"),
            note: t("modules.images.submodules.deletion.note"),
          },
          control: { name: t("modules.images.submodules.control.name") },
          consumers: {
            name: t("modules.images.submodules.consumers.name"),
            note: t("modules.images.submodules.consumers.note"),
          },
        },
      },
    },
  };
}
