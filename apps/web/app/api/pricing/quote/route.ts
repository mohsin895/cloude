import { NextResponse, type NextRequest } from "next/server";
import { cookies } from "next/headers";
import { backend } from "@/lib/auth/backend";
import { COOKIE } from "@/lib/auth/cookies";
import { getActiveOrg, ORG_COOKIE } from "@/lib/portal/org";

/* Live price quotes for the configuration wizard. The browser posts here; this route calls Laravel
   with the site key (so the visitor's IP is used for rate limits) and, for a signed-in customer,
   their session and active organisation, so contract prices and per-customer promotion rules apply.
   Laravel decides everything; this route only forwards. */
export async function POST(req: NextRequest) {
  let body: Record<string, unknown>;
  try {
    body = (await req.json()) as Record<string, unknown>;
  } catch {
    return NextResponse.json({ detail: "Invalid request." }, { status: 400 });
  }
  const jar = await cookies();
  const signedIn = Boolean(jar.get(COOKIE.customer.name)?.value);
  // The portal remembers the active organisation in a cookie; without it, the first one is used.
  const org = signedIn ? jar.get(ORG_COOKIE)?.value ?? (await getActiveOrg())?.org.id : undefined;
  const payload = { ...body, organization_id: org };
  const res = await backend<unknown>("/public/pricing/quote", { method: "POST", body: payload, auth: signedIn ? "customer" : null });
  if (!res.ok) return NextResponse.json(res.problem, { status: res.status || 502 });
  return NextResponse.json({ data: res.data }, { headers: { "Cache-Control": "no-store" } });
}
