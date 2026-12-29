import { readdirSync, readFileSync } from "node:fs";
import path from "node:path";
import { describe, expect, it } from "vitest";
import { addressesOf } from "@/context/shared/real-time/domain/RealtimeTopic";

const ANSWER = { data: { collection: "urn:o:things", detail: "urn:o:thing:{id}" } };

describe("addressesOf", () => {
  it("puts the record's id in the place the API left, in the case the hub compares", () => {
    expect(
      addressesOf(ANSWER, [{ name: "collection" }, { name: "detail", id: "0190ABCD" }]),
    ).toEqual(["urn:o:things", "urn:o:thing:0190abcd"]);
  });

  it.each([
    ["no body", undefined],
    ["a null body", null],
    ["a body with no data", {}],
    ["null data", { data: null }],
    ["a missing topic", { data: { detail: "urn:o:thing:{id}" } }],
    ["a topic that is no string", { data: { collection: 1 } }],
    ["an empty topic", { data: { collection: "" } }],
  ])("answers null for %s", (_case, answer) => {
    expect(addressesOf(answer, [{ name: "collection" }])).toBeNull();
  });

  it("answers null rather than a template when a topic needs an id it was not given", () => {
    expect(addressesOf(ANSWER, [{ name: "detail" }])).toBeNull();
  });

  it("answers null when a topic has no place for the id it was given", () => {
    expect(addressesOf(ANSWER, [{ name: "collection", id: "0190abcd" }])).toBeNull();
  });
});

describe("the addresses of the topics", () => {
  it("are the API's to write: no file of the application spells one", () => {
    const root = path.resolve(__dirname, "../../../../../src");
    const files = readdirSync(root, { recursive: true, encoding: "utf8" }).filter((file) =>
      /\.tsx?$/.test(file),
    );

    expect(files).toContain(path.join("context/backoffice/bank/infrastructure/bankRealtime.ts"));
    expect(
      files.filter((file) => readFileSync(path.join(root, file), "utf8").includes("urn:erpify")),
    ).toEqual([]);
  });
});
