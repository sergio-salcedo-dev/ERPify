import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { screen } from "@testing-library/react";
import { renderWithIntl } from "../../_intl";
import { ProblemDisplay } from "@/components/erpify/ProblemDisplay";
import { SurfaceLanguage } from "@/context/shared/i18n/infrastructure/ui/SurfaceLanguage";
import { Locale } from "@/context/shared/i18n/domain/Locale";
import { receivedIn } from "@/context/shared/error/domain/problemLanguage";
import type { ProblemDetails } from "@/context/shared/error/domain/ProblemDetails";
import { NodeEnv } from "@/context/shared/environment/domain/NodeEnv";

const baseProblem: ProblemDetails = {
  type: "bank-not-found",
  title: "Bank not found",
  status: 404,
  detail: "No bank exists with that identifier.",
  instance: "01926e7e-7b8a-7c4e-9f31-a2b7d1e4f5c6",
  "correlation-id": "01926e7e-7b8a-7c4e-9f30-000000000001",
};

const SENSITIVE_DEBUG = {
  exception_class: String.raw`Symfony\Component\HttpKernel\Exception\NotFoundHttpException`,
  message: "secret token=sk_live_42",
  file: "/app/src/Backoffice/Bank/Infrastructure/Controller/BankSearchController.php",
  line: 41,
  previous_chain: [
    {
      exception_class: "InvalidArgumentException",
      message: "internal: connection_string=postgres://user:hunter2@db",
      file: "/app/vendor/foo/bar.php",
      line: 12,
    },
  ],
};

describe("ProblemDisplay", () => {
  it("renders title and detail verbatim from the API envelope", () => {
    renderWithIntl(<ProblemDisplay problem={baseProblem} />);
    expect(screen.getByTestId("problem-display__title")).toHaveTextContent("Bank not found");
    expect(screen.getByTestId("problem-display__detail")).toHaveTextContent(
      "No bank exists with that identifier.",
    );
  });

  it("words the problems this application mints in the reader's language", () => {
    const minted = [
      ["network-error", "No se ha podido conectar con el servidor", "Revisa tu conexión"],
      ["request-timeout", "El servidor no ha respondido a tiempo", "Si estabas guardando algo"],
    ];
    for (const [type, title, detail] of minted) {
      const { unmount } = renderWithIntl(
        <ProblemDisplay problem={{ ...baseProblem, type, status: 0 }} />,
        Locale.ES,
      );
      expect(screen.getByTestId("problem-display__title")).toHaveTextContent(title);
      expect(screen.getByTestId("problem-display__title")).toHaveAttribute("lang", "es");
      expect(screen.getByTestId("problem-display__detail")).toHaveTextContent(detail);
      expect(screen.getByTestId("problem-display__detail")).toHaveAttribute("lang", "es");
      unmount();
    }
  });

  it("keeps the diagnostic of an unexpected envelope in English under a translated title", () => {
    renderWithIntl(
      <ProblemDisplay
        problem={{
          ...baseProblem,
          type: "malformed-response-envelope",
          status: 200,
          detail: "Unexpected response body shape for /api/v1/x",
        }}
      />,
      Locale.ES,
    );
    expect(screen.getByTestId("problem-display__title")).toHaveTextContent(
      "La respuesta del servidor no tiene el formato esperado",
    );
    const detail = screen.getByTestId("problem-display__detail");
    expect(detail).toHaveTextContent("Unexpected response body shape for /api/v1/x");
    expect(detail).toHaveAttribute("lang", "en");
  });

  it.each([
    [Locale.ES, "No se ha encontrado el banco."],
    [Locale.EN, "Bank not found."],
  ])("shows a server problem as received, in the %s it was answered in", (language, sentence) => {
    renderWithIntl(
      <ProblemDisplay problem={receivedIn({ ...baseProblem, title: sentence }, language)} />,
      Locale.ES,
    );
    const title = screen.getByTestId("problem-display__title");
    expect(title).toHaveTextContent(sentence);
    expect(title).toHaveAttribute("lang", language);
  });

  it("declares English for a problem this application built, whatever its type", () => {
    renderWithIntl(
      <ProblemDisplay problem={{ ...baseProblem, type: "invalid-uuid" }} />,
      Locale.ES,
    );
    expect(screen.getByTestId("problem-display__title")).toHaveAttribute("lang", "en");
  });

  it("shows a surface's own title in the language of the surface, over the detail it did not replace", () => {
    renderWithIntl(
      <SurfaceLanguage lang={Locale.EN}>
        <ProblemDisplay
          problem={{ ...baseProblem, type: "request-timeout" }}
          words={{ title: "It may have been saved." }}
        />
      </SurfaceLanguage>,
      Locale.ES,
    );
    expect(screen.getByTestId("problem-display__detail")).toHaveTextContent(
      /^Si estabas guardando/,
    );
    expect(screen.getByTestId("problem-display__detail")).toHaveAttribute("lang", "es");
    const title = screen.getByTestId("problem-display__title");
    expect(title).toHaveTextContent("It may have been saved.");
    expect(title).toHaveAttribute("lang", "en");
  });

  it("renders a status pill and the opaque problem type label", () => {
    renderWithIntl(<ProblemDisplay problem={baseProblem} />);
    expect(screen.getByTestId("problem-display__status")).toHaveTextContent("HTTP 404");
    expect(screen.getByTestId("problem-display__type")).toHaveTextContent("bank-not-found");
  });

  it.each([Locale.EN, Locale.ES])(
    "gives a failure of the page itself no pill in %s: no request went unanswered",
    (locale) => {
      renderWithIntl(
        <ProblemDisplay problem={{ ...baseProblem, type: "about:blank", status: 0 }} />,
        locale,
      );
      expect(screen.queryByTestId("problem-display__status")).not.toBeInTheDocument();
      expect(screen.getByRole("alert")).not.toHaveTextContent(/No response|Sin respuesta/);
    },
  );

  it("falls back to a textual status when the synthetic 0 sentinel is used", () => {
    renderWithIntl(
      <ProblemDisplay problem={{ ...baseProblem, status: 0, title: "Network unreachable" }} />,
    );
    expect(screen.getByTestId("problem-display__status")).toHaveTextContent("No response");
  });

  // "No response" asserts the opposite of what a timeout means: the request may well have been
  // received and applied, which is the entire distinction `request-timeout` exists to draw. The
  // pill was contradicting the type printed beside it.
  it("says a request was given up on rather than unanswered, for a timeout", () => {
    renderWithIntl(
      <ProblemDisplay
        problem={{
          ...baseProblem,
          type: "request-timeout",
          status: 0,
          title: "The server did not answer in time",
        }}
      />,
    );
    expect(screen.getByTestId("problem-display__status")).toHaveTextContent("Timed out");
  });

  it("keeps the no-response pill for the transport failure that earned it", () => {
    renderWithIntl(
      <ProblemDisplay
        problem={{
          ...baseProblem,
          type: "network-error",
          status: 0,
          title: "Could not reach the server",
        }}
      />,
    );
    expect(screen.getByTestId("problem-display__status")).toHaveTextContent("No response");
  });

  // Only status 0 consults the type, which is what keeps this component status-keyed: a problem
  // type it has never seen still prints its own code.
  it("prints the numeric code for a type it has never heard of", () => {
    renderWithIntl(
      <ProblemDisplay problem={{ ...baseProblem, type: "some-future-type", status: 409 }} />,
    );
    expect(screen.getByTestId("problem-display__status")).toHaveTextContent("HTTP 409");
  });

  it("renders the correlation ID as a copyable chip", () => {
    renderWithIntl(<ProblemDisplay problem={baseProblem} />);
    expect(screen.getByRole("button", { name: /Copy correlation ID/ })).toBeInTheDocument();
  });

  it("renders violations attached to fields when present", () => {
    const violations = [
      { field: "name", message: "must not be blank", code: "NotBlank" },
      { field: "iban", message: "invalid format", code: "Iban" },
    ];
    renderWithIntl(<ProblemDisplay problem={{ ...baseProblem, status: 422, violations }} />);
    const list = screen.getByTestId("problem-display__violations");
    expect(list).toHaveTextContent("name");
    expect(list).toHaveTextContent("must not be blank");
    expect(list).toHaveTextContent("iban");
    expect(list).toHaveTextContent("invalid format");
  });

  it("prints a violation that names no field as its message alone", () => {
    const violations = [
      { message: "must not be blank" },
    ] as unknown as ProblemDetails["violations"];
    renderWithIntl(<ProblemDisplay problem={{ ...baseProblem, status: 422, violations }} />);
    expect(screen.getByTestId("problem-display__violations").textContent).toBe("must not be blank");
  });

  it("declares each violation in the language of the answer, even under a title the surface wrote", () => {
    const received = receivedIn(
      { ...baseProblem, status: 422, violations: [{ field: "name", message: "Es obligatorio." }] },
      Locale.ES,
    );
    renderWithIntl(
      <ProblemDisplay problem={received} words={{ title: "No se ha guardado." }} />,
      Locale.ES,
    );
    expect(screen.getByText(/Es obligatorio\./)).toHaveAttribute("lang", "es");
    expect(screen.getByText("name")).toHaveAttribute("lang", "en");
  });

  it("uses aria-live='assertive' for 5xx errors", () => {
    const { container } = renderWithIntl(
      <ProblemDisplay problem={{ ...baseProblem, status: 500, title: "Internal server error" }} />,
    );
    expect(container.querySelector('[role="alert"]')).toHaveAttribute("aria-live", "assertive");
  });

  it("uses aria-live='assertive' for the synthetic 0 sentinel (transport error)", () => {
    const { container } = renderWithIntl(
      <ProblemDisplay problem={{ ...baseProblem, status: 0, title: "Network unreachable" }} />,
    );
    expect(container.querySelector('[role="alert"]')).toHaveAttribute("aria-live", "assertive");
  });

  it("uses aria-live='polite' for 4xx errors", () => {
    const { container } = renderWithIntl(<ProblemDisplay problem={baseProblem} />);
    expect(container.querySelector('[role="alert"]')).toHaveAttribute("aria-live", "polite");
  });

  it("exposes the problem type and status via data attributes for routing/styling hooks", () => {
    const { container } = renderWithIntl(<ProblemDisplay problem={baseProblem} />);
    const root = container.querySelector('[data-problem-type="bank-not-found"]');
    expect(root).toBeTruthy();
    expect(root).toHaveAttribute("data-problem-status", "404");
  });
});

describe("ProblemDisplay — debug rendering (development / test)", () => {
  beforeEach(() => {
    vi.stubEnv("NODE_ENV", NodeEnv.DEVELOPMENT);
  });

  afterEach(() => {
    vi.unstubAllEnvs();
  });

  it("renders the API debug block with exception, file:line and the previous chain", () => {
    renderWithIntl(
      <ProblemDisplay
        problem={{ ...baseProblem, status: 500, title: "Server error", debug: SENSITIVE_DEBUG }}
      />,
    );
    const debug = screen.getByTestId("problem-display__debug");
    expect(debug).toBeInTheDocument();
    expect(debug).toHaveTextContent(String.raw`Symfony\Component\HttpKernel`);
    expect(debug).toHaveTextContent("BankSearchController.php");
    expect(debug).toHaveTextContent(":41");
    expect(debug).toHaveTextContent("InvalidArgumentException");
  });

  it("hides the debug block when the API envelope has no `debug` extension", () => {
    renderWithIntl(<ProblemDisplay problem={baseProblem} />);
    expect(screen.queryByTestId("problem-display__debug")).toBeNull();
  });
});

describe("ProblemDisplay — production redaction (only generic messages)", () => {
  beforeEach(() => {
    vi.stubEnv("NODE_ENV", NodeEnv.PRODUCTION);
  });

  afterEach(() => {
    vi.unstubAllEnvs();
  });

  it("never renders the debug block, even when the API leaks one", () => {
    renderWithIntl(
      <ProblemDisplay
        problem={{ ...baseProblem, status: 500, title: "Server error", debug: SENSITIVE_DEBUG }}
      />,
    );
    expect(screen.queryByTestId("problem-display__debug")).toBeNull();
  });

  it("never leaks framework class names, file paths, line numbers or secrets", () => {
    const { container } = renderWithIntl(
      <ProblemDisplay
        problem={{
          ...baseProblem,
          status: 500,
          title: "Server error",
          detail: "Generic message safe for users.",
          debug: SENSITIVE_DEBUG,
        }}
      />,
    );
    const text = container.textContent ?? "";
    expect(text).not.toMatch(/Symfony\\Component/);
    expect(text).not.toMatch(/HttpKernel/);
    expect(text).not.toMatch(/\.php/);
    expect(text).not.toMatch(/BankSearchController/);
    expect(text).not.toMatch(/sk_live_/);
    expect(text).not.toMatch(/hunter2/);
    expect(text).not.toMatch(/connection_string/);
  });

  it("still renders the API-provided generic title and detail (safe for end users)", () => {
    renderWithIntl(
      <ProblemDisplay
        problem={{
          ...baseProblem,
          status: 500,
          title: "Something went wrong",
          detail: "Please try again later.",
          debug: SENSITIVE_DEBUG,
        }}
      />,
    );
    expect(screen.getByTestId("problem-display__title")).toHaveTextContent("Something went wrong");
    expect(screen.getByTestId("problem-display__detail")).toHaveTextContent(
      "Please try again later.",
    );
  });
});
