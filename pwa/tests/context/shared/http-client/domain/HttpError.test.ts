import { describe, expect, it } from "vitest";
import { HttpError } from "@/context/shared/http-client/domain/HttpError";

describe("HttpError", () => {
  // Its message is what telemetry records and groups by.
  it("reports alike whatever language the title is in, and never carries the title", () => {
    const problem = { type: "bank-not-found", status: 404, instance: "i", "correlation-id": "c" };

    const english = new HttpError({ ...problem, title: "Bank with id <42> not found." });
    const spanish = new HttpError({ ...problem, title: "No se ha encontrado el banco." });

    expect(english.message).toBe("bank-not-found (404)");
    expect(spanish.message).toBe(english.message);
    expect(spanish.problem.title).toBe("No se ha encontrado el banco.");
  });
});
