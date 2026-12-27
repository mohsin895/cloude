import { NextResponse, type NextRequest } from "next/server";
import { backendRaw } from "@/lib/auth/backend";
import { getStaff } from "@/lib/auth/session";

/* Accounting exports (CSV) streamed from the API with the staff session. */
const REPORTS = new Set(["journal", "trial_balance", "invoices", "credit_notes", "payments", "tax"]);
const DATE = /^\d{4}-\d{2}-\d{2}$/;

export async function GET(req: NextRequest) {
  const sp = req.nextUrl.searchParams;
  const report = sp.get("report") ?? "";
  const from = sp.get("from") ?? "";
  const to = sp.get("to") ?? "";
  if (!REPORTS.has(report) || !DATE.test(from) || !DATE.test(to)) return NextResponse.json({ detail: "Choose a report and a date range." }, { status: 422 });
  if (!(await getStaff())) return NextResponse.redirect(new URL("/admin/login", req.url));
  const res = await backendRaw(`/staff/billing/exports/${report}?from=${from}&to=${to}`, { auth: "staff" });
  if (!res) return NextResponse.json({ detail: "The API is unavailable." }, { status: 502 });
  if (!res.ok || !res.body) {
    const body = await res.json().catch(() => ({}));
    return NextResponse.json({ detail: (body as { detail?: string }).detail ?? "Export failed." }, { status: res.status });
  }
  return new NextResponse(res.body, { headers: { "Content-Type": "text/csv; charset=utf-8", "Content-Disposition": res.headers.get("content-disposition") ?? `attachment; filename="${report}.csv"`, "Cache-Control": "no-store" } });
}
