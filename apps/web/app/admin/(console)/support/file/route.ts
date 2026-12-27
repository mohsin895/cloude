import { NextResponse, type NextRequest } from "next/server";
import { backendRaw } from "@/lib/auth/backend";
import { getStaff } from "@/lib/auth/session";

/* Staff download of a ticket attachment. Only files that passed the security check are served by the API; the response is forced to a download. */
const ID = /^[0-9a-z]{26}$/;
export async function GET(req: NextRequest) {
  const ticket = req.nextUrl.searchParams.get("ticket") ?? "";
  const file = req.nextUrl.searchParams.get("file") ?? "";
  if (!ID.test(ticket) || !ID.test(file)) return NextResponse.json({ detail: "File not found." }, { status: 404 });
  if (!(await getStaff())) return NextResponse.redirect(new URL("/admin/login", req.url));
  const res = await backendRaw(`/staff/support/tickets/${ticket}/attachments/${file}`, { auth: "staff" });
  if (!res || !res.ok || !res.body) return NextResponse.json({ detail: "This file is not available." }, { status: res?.status === 404 ? 404 : 403 });
  return new NextResponse(res.body, { headers: { "Content-Type": "application/octet-stream", "Content-Disposition": res.headers.get("content-disposition") ?? "attachment", "X-Content-Type-Options": "nosniff", "Content-Security-Policy": "sandbox; default-src 'none'", "Cache-Control": "private, no-store" } });
}
