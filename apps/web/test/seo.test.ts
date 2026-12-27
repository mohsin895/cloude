import { describe, expect, it } from "vitest";
import { clampDescription, pageMetadata } from "@/lib/seo";

describe("metadata", () => {
  it("never lets a description exceed 160 characters or end mid-word", () => {
    const long = "Search and register .com domains with NELSIS CLOUD. First year from $9.99, with the renewal price shown up front. DNS management included and WHOIS privacy where the registry allows it.";
    const c = clampDescription(long);
    expect(c.length).toBeLessThanOrEqual(160);
    expect(c.endsWith("…")).toBe(true);
    expect(long.startsWith(c.slice(0, -1))).toBe(true);
    expect(clampDescription("Short and fine.")).toBe("Short and fine.");
  });
  it("sets a canonical URL, an Open Graph image and a Twitter image on every page", () => {
    const m = pageMetadata({ title: "Pricing", description: "x".repeat(60), path: "/pricing" });
    expect(String(m.alternates?.canonical)).toMatch(/\/pricing$/);
    expect(JSON.stringify(m.openGraph?.images)).toContain("/opengraph-image");
    expect(JSON.stringify(m.twitter?.images)).toContain("/opengraph-image");
  });
  it("marks noindex pages explicitly", () => {
    expect(pageMetadata({ title: "t", description: "d".repeat(60), path: "/x", noindex: true }).robots).toMatchObject({ index: false });
  });
});
