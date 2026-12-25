import { describe, expect, it } from "vitest";
import {
  SystemStatus,
  aggregateSystemStatus,
} from "@/context/shared/system-status/domain/SystemStatus";
import {
  useSystemStatusWords,
  type NamedComponentStatus,
} from "@/context/shared/system-status/infrastructure/ui/useSystemStatusWords";
import { Locale } from "@/context/shared/i18n/domain/Locale";
import { renderHookWithIntl } from "../../../../_intl";

function wordsIn(locale: Locale) {
  return renderHookWithIntl(() => useSystemStatusWords(), locale).result.current;
}

describe("the words of a system status", () => {
  it.each([
    [Locale.EN, SystemStatus.OPERATIONAL, "All Systems Operational", "Operational"],
    [Locale.EN, SystemStatus.DEGRADED, "Partial Service Disruption", "Degraded"],
    [Locale.EN, SystemStatus.DISRUPTED, "Service Disruption", "Disrupted"],
    [Locale.EN, SystemStatus.CHECKING, "Checking system status…", "Checking…"],
    [
      Locale.ES,
      SystemStatus.OPERATIONAL,
      "Todos los sistemas en funcionamiento",
      "En funcionamiento",
    ],
    [Locale.ES, SystemStatus.DEGRADED, "Interrupción parcial del servicio", "Servicio degradado"],
    [Locale.ES, SystemStatus.DISRUPTED, "Interrupción del servicio", "Servicio interrumpido"],
    [Locale.ES, SystemStatus.CHECKING, "Comprobando el estado del sistema…", "Comprobando…"],
  ])("in %s, %s", (locale, status, headline, label) => {
    const words = wordsIn(locale);

    expect(words.headline(status)).toBe(headline);
    expect(words.label(status)).toBe(label);
  });
});

describe("the roll call", () => {
  const ALL: readonly NamedComponentStatus[] = Object.values(SystemStatus).map((status) => ({
    name: "API",
    status,
  }));

  it("names every component with its status, one whole sentence each", () => {
    expect(wordsIn(Locale.EN).rollCall(ALL)).toBe(
      "API: Checking. API: Operational. API: Degraded. API: Disrupted.",
    );
    expect(wordsIn(Locale.ES).rollCall(ALL)).toBe(
      "API: comprobando. API: en funcionamiento. API: servicio degradado. API: servicio interrumpido.",
    );
  });

  it("changes when a component moves under an aggregate that does not", () => {
    // Worst-wins folds a non-dominant component away, so the banner's headline is the same before and
    // after: without this line the change is visible in a row and announced nowhere.
    const before: readonly NamedComponentStatus[] = [
      { name: "BackOffice API", status: SystemStatus.DISRUPTED },
      { name: "Database", status: SystemStatus.OPERATIONAL },
    ];
    const after: readonly NamedComponentStatus[] = [
      { name: "BackOffice API", status: SystemStatus.DISRUPTED },
      { name: "Database", status: SystemStatus.DEGRADED },
    ];
    const aggregate = (components: readonly NamedComponentStatus[]) =>
      aggregateSystemStatus(components.map(({ status }) => ({ status, datetime: null }))).status;
    const { rollCall } = wordsIn(Locale.EN);

    expect(aggregate(after)).toBe(aggregate(before));
    expect(rollCall(after)).not.toBe(rollCall(before));
  });

  it("says nothing for no components", () => {
    expect(wordsIn(Locale.EN).rollCall([])).toBe("");
  });
});
