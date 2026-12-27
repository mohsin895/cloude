import { describe, expect, it, vi } from "vitest";

vi.mock("next/headers", () => ({ cookies: vi.fn() }));
vi.mock("next/navigation", () => ({ redirect: vi.fn() }));
vi.mock("server-only", () => ({}));

describe("safeNext", () => {
  it("keeps same-site paths", async () => {
    const { safeNext } = await import("@/lib/auth/session");
    expect(safeNext("/account/orders?x=1#top", "/")).toBe("/account/orders?x=1#top");
  });
  it.each(["//evil.example", "/\\evil.example", "/\t/evil.example", "/\n/evil.example", "/\r/evil.example", "https://evil.example", "javascript:alert(1)", "evil", "", null, undefined, 5, "/" + "a".repeat(3000)])(
    "refuses %j",
    async (v) => {
      const { safeNext } = await import("@/lib/auth/session");
      expect(safeNext(v, "/fallback")).toBe("/fallback");
    },
  );
});

describe("paymentRedirect", () => {
  it("allows https gateways and same-site paths only", async () => {
    const { paymentRedirect } = await import("@/lib/auth/session");
    expect(paymentRedirect("https://sandbox.sslcommerz.com/x?y=1", "/f")).toBe("https://sandbox.sslcommerz.com/x?y=1");
    expect(paymentRedirect("/payments/sandbox/abc", "/f")).toBe("/payments/sandbox/abc");
    for (const bad of ["javascript:alert(1)", "data:text/html,x", "http://evil.example", "//evil.example", "ftp://x", 5, null]) expect(paymentRedirect(bad, "/f")).toBe("/f");
  });
});
