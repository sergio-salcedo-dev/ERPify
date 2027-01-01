import { useLayoutEffect } from "react";
import { afterEach, describe, expect, it } from "vitest";
import { cleanup, screen } from "@testing-library/react";
import { ConcealedSecret } from "@/app/backoffice/_components/ConcealedSecret";
import { endHeldMove, noteSessionGone } from "@/context/shared/navigation/application/heldMove";
import { renderWithIntl } from "../../_intl";

afterEach(() => {
  cleanup();
  endHeldMove();
});

describe("<ConcealedSecret>", () => {
  it("ends out of sight when the session goes between its first paint and its listening", () => {
    const drawn: string[] = [];
    // A layout effect runs with the secret on the page and before anything has subscribed.
    const Secret = () => {
      useLayoutEffect(() => {
        drawn.push(document.body.textContent ?? "");
        noteSessionGone();
      }, []);
      return <p>sel.ver</p>;
    };

    renderWithIntl(
      <ConcealedSecret testId="show">
        <Secret />
      </ConcealedSecret>,
    );

    expect(drawn).toEqual(["sel.ver"]);
    expect(document.body).not.toHaveTextContent("sel.ver");
    expect(screen.getByTestId("show")).toBeInTheDocument();
  });
});
