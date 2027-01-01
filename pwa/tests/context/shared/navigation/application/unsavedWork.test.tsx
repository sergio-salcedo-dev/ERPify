import { useLayoutEffect } from "react";
import { afterEach, describe, expect, it } from "vitest";
import { act, cleanup, render, renderHook } from "@testing-library/react";
import { z } from "zod";
import {
  hasUnsavedWork,
  registerUnsavedWork,
} from "@/context/shared/navigation/application/unsavedWork";
import { useUnsavedWork } from "@/context/shared/navigation/application/useUnsavedWork";
import { useZodForm } from "@/context/shared/validation/infrastructure";

afterEach(cleanup);

describe("unsaved work", () => {
  it("asks everybody who registered, and forgets who left", () => {
    let dirty = false;
    const release = registerUnsavedWork(() => dirty);
    const releaseClean = registerUnsavedWork(() => false);

    expect(hasUnsavedWork()).toBe(false);
    dirty = true;
    expect(hasUnsavedWork()).toBe(true);
    release();
    expect(hasUnsavedWork()).toBe(false);
    releaseClean();
  });

  it("follows a component's answer, and ends with the component", () => {
    const { rerender, unmount } = renderHook(({ busy }) => useUnsavedWork(busy), {
      initialProps: { busy: false },
    });

    expect(hasUnsavedWork()).toBe(false);
    rerender({ busy: true });
    expect(hasUnsavedWork()).toBe(true);
    unmount();
    expect(hasUnsavedWork()).toBe(false);
  });

  it("answers from the moment what it holds is on the page", () => {
    const answers: boolean[] = [];
    const Holder = () => {
      useUnsavedWork(true);
      return null;
    };
    const Asker = () => {
      useLayoutEffect(() => void answers.push(hasUnsavedWork()), []);
      return null;
    };

    render(
      <>
        <Holder />
        <Asker />
      </>,
    );

    expect(answers).toEqual([true]);
  });

  it("knows a form that was typed into, until it is put back as it was", async () => {
    const { result } = renderHook(() =>
      useZodForm<{ name: string }>(z.object({ name: z.string() }), {
        defaultValues: { name: "" },
      }),
    );
    expect(hasUnsavedWork()).toBe(false);

    act(() => result.current.setValue("name", "Banco", { shouldDirty: true }));
    expect(hasUnsavedWork()).toBe(true);

    act(() => result.current.reset());
    expect(hasUnsavedWork()).toBe(false);
  });
});
