import { NextResponse, type NextRequest } from "next/server";
import { backendRaw } from "@/lib/auth/backend";
import { getActiveOrg } from "@/lib/portal/org";

/* Invoice and credit-note PDF downloads. The browser asks this route; it calls the API with the
   session in the httpOnly cookie and streams the PDF back. Only the active organisation's documents. */
const KINDS: Record<string, string> = { invoice: "invoices", "credit-note": "credit-notes" };

export async function GET(req: NextRequest) {
  const kind = KINDS[req.nextUrl.searchParams.get("kind") ?? ""];
  const id = req.nextUrl.searchParams.get("id") ?? "";
  if (!kind || !/^[0-9a-z]{26}$/.test(id)) return NextResponse.json({ detail: "Unknown document." }, { status: 404 });
  const active = await getActiveOrg();
  if (!active) return NextResponse.redirect(new URL("/login?next=/account/billing/invoices", req.url));
  const res = await backendRaw(`/organizations/${active.org.id}/billing/${kind}/${id}/pdf`, { auth: "customer" });
  if (!res) return NextResponse.json({ detail: "The account service is temporarily unavailable." }, { status: 502 });
  if (!res.ok || !res.body) return NextResponse.json({ detail: "Document not found." }, { status: res.status === 403 ? 403 : 404 });
  return new NextResponse(res.body, { status: 200, headers: {
    "Content-Type": "application/pdf",
    "Content-Disposition": res.headers.get("content-disposition") ?? `attachment; filename="${id}.pdf"`,
    "Cache-Control": "no-store, private",
  } });
}
