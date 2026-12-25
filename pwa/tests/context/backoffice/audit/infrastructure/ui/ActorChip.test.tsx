import { describe, expect, it } from "vitest";
import { screen } from "@testing-library/react";
import { renderWithIntl } from "../../../../../_intl";
import { ActorChip } from "@/context/backoffice/audit/infrastructure/ui/ActorChip";

const ACTOR_ID = "019f0427-61f7-71d6-ae8f-b91d41227c29";

describe("ActorChip", () => {
  it("shows the type, a middle-truncated id, and a copy control when an id is present", () => {
    renderWithIntl(<ActorChip actorType="user" actorId={ACTOR_ID} testId="row-actor" />);
    expect(screen.getByText("user")).toBeInTheDocument();
    // Middle-truncated, but the full id is the copy value + title.
    expect(screen.getByText("019f04…7c29")).toBeInTheDocument();
    expect(screen.getByRole("button", { name: /copy actor id/i })).toBeInTheDocument();
  });

  it("omits id and copy for actors that never carry one (anonymous, system)", () => {
    renderWithIntl(<ActorChip actorType="anonymous" actorId={null} />);
    expect(screen.getByText("anonymous")).toBeInTheDocument();
    expect(screen.queryByRole("button", { name: /copy actor id/i })).toBeNull();
  });

  it("renders the anonymized GDPR variant as a distinct thing, never an id", () => {
    renderWithIntl(
      <ActorChip actorType="user" actorId={ACTOR_ID} actorErased testId="row-actor" />,
    );
    expect(screen.getByText("anonymized (GDPR)")).toBeInTheDocument();
    expect(screen.getByText("· not identifiable")).toBeInTheDocument();
    // The post-erasure UUID is NEVER shown as an id, and there is nothing to copy.
    expect(screen.queryByText(/019f04/)).toBeNull();
    expect(screen.queryByRole("button", { name: /copy actor id/i })).toBeNull();
  });
});
