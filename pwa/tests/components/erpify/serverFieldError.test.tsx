import { screen } from "@testing-library/react";
import { useEffect } from "react";
import { useForm } from "react-hook-form";
import { describe, expect, it } from "vitest";
import { FormField, serverFieldError } from "@/components/erpify";
import { receivedIn } from "@/context/shared/error/domain/problemLanguage";
import { Locale } from "@/context/shared/i18n/domain/Locale";
import type { ProblemDetails } from "@/context/shared/error/domain/ProblemDetails";
import { renderWithIntl } from "../../_intl";

const REFUSED: ProblemDetails = {
  type: "invalid-current-password",
  title: "La contraseña actual que has introducido no es correcta.",
  status: 403,
  instance: "i",
  "correlation-id": "c",
};

function Refused({ problem }: Readonly<{ problem: ProblemDetails | null }>) {
  const { register, setError, formState } = useForm<{ password: string }>();
  useEffect(() => {
    setError(
      "password",
      problem === null ? { type: "required", message: "Required." } : serverFieldError(problem),
    );
  }, [problem, setError]);
  return (
    <div lang="en">
      <FormField name="password" label="Password" error={formState.errors.password}>
        <input {...register("password")} />
      </FormField>
    </div>
  );
}

describe("serverFieldError", () => {
  it("keeps the language of the refusal on the field, inside a surface in another one", async () => {
    renderWithIntl(<Refused problem={receivedIn(REFUSED, Locale.ES)} />, Locale.ES);

    const error = await screen.findByRole("alert");
    expect(error).toHaveTextContent(REFUSED.title);
    expect(error).toHaveAttribute("lang", "es");
  });

  it("leaves a sentence of the form's own in the language of the form", async () => {
    renderWithIntl(<Refused problem={null} />, Locale.ES);

    expect(await screen.findByRole("alert")).not.toHaveAttribute("lang");
  });
});
