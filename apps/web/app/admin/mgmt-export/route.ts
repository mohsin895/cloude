import { NextResponse, type NextRequest } from "next/server";
import { backendRaw } from "@/lib/auth/backend";
import { getStaff } from "@/lib/auth/session";

/* CSV exports of a report or a record list, streamed from the API with the staff session. The API checks the
   permission (reports.export plus the report's own) and logs every export; this only forwards. */
const KEY = /^[a-z0-9-]{2,40}$/;

export async function GET(req: NextRequest) {
  const sp = req.nextUrl.searchParams;
  const kind = sp.get("kind");
  const key = sp.get("key") ?? "";
  if ((kind !== "report" && kind !== "resource") || !KEY.test(key)) return NextResponse.json({ detail: "Choose what to export." }, { status: 422 });
  if (!(await getStaff())) return NextResponse.redirect(new URL("/admin/login", req.url));
  const forward = new URLSearchParams({ format: "csv" });
  for (const [k, v] of sp) {
    if (["kind", "key", "page", "format", "per_page"].includes(k) || !/^[a-z_]{1,30}$/.test(k) || v.length > 100) continue;
    forward.set(k, v);
  }
  const path = kind === "report" ? `/staff/mgmt/reports/${key}` : `/staff/mgmt/resources/${key}`;
  const res = await backendRaw(`${path}?${forward}`, { auth: "staff" });
  if (!res) return NextResponse.json({ detail: "The API is unavailable." }, { status: 502 });
  if (!res.ok || !res.body) {
    const body = await res.json().catch(() => ({}));
    return NextResponse.json({ detail: (body as { detail?: string }).detail ?? "Export failed." }, { status: res.status });
  }
  return new NextResponse(res.body, { headers: { "Content-Type": "text/csv; charset=utf-8", "Content-Disposition": res.headers.get("content-disposition") ?? `attachment; filename="${key}.csv"`, "Cache-Control": "no-store" } });
}
