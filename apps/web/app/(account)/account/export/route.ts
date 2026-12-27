import { NextResponse, type NextRequest } from "next/server";
import { backendRaw } from "@/lib/auth/backend";
import { getActiveOrg } from "@/lib/portal/org";

/* CSV export proxy: the browser asks this route, which calls the API with the session held in the
   httpOnly cookie and streams the file back. Only these list endpoints can be exported. */
const RESOURCES: Record<string, string> = {
  services: "services", domains: "domains", invoices: "billing/invoices", payments: "billing/payments", wallet: "billing/wallet", tickets: "support/tickets",
};

export async function GET(req: NextRequest) {
  const resource = req.nextUrl.searchParams.get("resource") ?? "";
  const path = RESOURCES[resource];
  if (!path) return NextResponse.json({ detail: "Unknown export." }, { status: 404 });
  const active = await getActiveOrg();
  if (!active) return NextResponse.redirect(new URL("/login?next=/account", req.url));

  const query = new URLSearchParams(req.nextUrl.searchParams);
  query.delete("resource");
  query.delete("page");
  query.delete("per_page");
  query.set("format", "csv");
  const res = await backendRaw(`/organizations/${active.org.id}/${path}?${query}`, { auth: "customer" });
  if (!res) return NextResponse.json({ detail: "The account service is temporarily unavailable." }, { status: 502 });
  if (!res.ok || !res.body) {
    const body = await res.json().catch(() => ({}));
    return NextResponse.json({ detail: (body as { detail?: string }).detail ?? "Export failed." }, { status: res.status });
  }
  return new NextResponse(res.body, {
    status: 200,
    headers: {
      "Content-Type": res.headers.get("content-type") ?? "text/csv; charset=utf-8",
      "Content-Disposition": res.headers.get("content-disposition") ?? `attachment; filename="${resource}.csv"`,
      "Cache-Control": "no-store",
    },
  });
}
