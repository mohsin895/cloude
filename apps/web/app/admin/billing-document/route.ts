import { NextResponse, type NextRequest } from "next/server";
import { backendRaw } from "@/lib/auth/backend";
import { getStaff } from "@/lib/auth/session";

/* Staff invoice PDF download (drafts included, marked as such by the API). */
export async function GET(req: NextRequest) {
  const id = req.nextUrl.searchParams.get("id") ?? "";
  if (!/^[0-9a-z]{26}$/.test(id)) return NextResponse.json({ detail: "Unknown document." }, { status: 404 });
  if (!(await getStaff())) return NextResponse.redirect(new URL("/admin/login", req.url));
  const res = await backendRaw(`/staff/billing/invoices/${id}/pdf`, { auth: "staff" });
  if (!res || !res.ok || !res.body) return NextResponse.json({ detail: "Document unavailable." }, { status: res?.status ?? 502 });
  return new NextResponse(res.body, { headers: { "Content-Type": "application/pdf", "Content-Disposition": res.headers.get("content-disposition") ?? `attachment; filename="${id}.pdf"`, "Cache-Control": "no-store, private" } });
}
