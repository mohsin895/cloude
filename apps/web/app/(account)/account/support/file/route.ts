import { NextResponse, type NextRequest } from "next/server";
import { backendRaw } from "@/lib/auth/backend";
import { getActiveOrg } from "@/lib/portal/org";

/* Ticket attachment download. The browser asks this route; it calls the API with the customer's session and streams the
   file back as a forced download. The API only serves files that passed the security check. */
const ID = /^[0-9a-z]{26}$/;

export async function GET(req: NextRequest) {
  const ticket = req.nextUrl.searchParams.get("ticket") ?? "";
  const file = req.nextUrl.searchParams.get("file") ?? "";
  if (!ID.test(ticket) || !ID.test(file)) return NextResponse.json({ detail: "File not found." }, { status: 404 });
  const active = await getActiveOrg();
  if (!active) return NextResponse.redirect(new URL("/login?next=/account/support", req.url));
  const res = await backendRaw(`/organizations/${active.org.id}/support/tickets/${ticket}/attachments/${file}`, { auth: "customer" });
  if (!res) return NextResponse.json({ detail: "The account service is temporarily unavailable." }, { status: 502 });
  if (!res.ok || !res.body) return NextResponse.json({ detail: "This file is not available." }, { status: res.status === 404 ? 404 : 403 });
  return new NextResponse(res.body, {
    status: 200,
    headers: {
      "Content-Type": "application/octet-stream",
      "Content-Disposition": res.headers.get("content-disposition") ?? "attachment",
      "X-Content-Type-Options": "nosniff",
      "Content-Security-Policy": "sandbox; default-src 'none'",
      "Cache-Control": "private, no-store",
    },
  });
}
