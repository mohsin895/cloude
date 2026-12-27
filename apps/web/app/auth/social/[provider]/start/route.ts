import { NextResponse, type NextRequest } from "next/server";
import { cookies } from "next/headers";
import { backend } from "@/lib/auth/backend";
import { safeNext } from "@/lib/auth/session";

/* Starts social sign-in (or linking, with ?intent=link) and sends the browser to the provider.
   The state value is generated and kept by Laravel; this route only remembers where to return to. */
export async function GET(req: NextRequest, { params }: { params: Promise<{ provider: string }> }) {
  const { provider } = await params;
  if (!/^[a-z]+$/.test(provider)) return NextResponse.redirect(new URL("/login", req.url));
  const link = req.nextUrl.searchParams.get("intent") === "link";
  const next = safeNext(req.nextUrl.searchParams.get("next"), link ? "/account/security" : "/account");

  const r = link
    ? await backend<{ authorization_url: string }>(`/auth/social/${provider}/link`, { method: "POST", auth: "customer" })
    : await backend<{ authorization_url: string }>(`/auth/social/${provider}/start`, { method: "POST" });
  if (!r.ok || !r.data.authorization_url.startsWith("https://")) {
    return NextResponse.redirect(new URL(link ? "/account/security?social_error=1" : `/login?error=${encodeURIComponent(r.ok ? "provider" : r.problem.code)}`, req.url));
  }
  (await cookies()).set("ncl_social_next", next, { httpOnly: true, sameSite: "lax", path: "/auth/social", maxAge: 600, secure: process.env.NODE_ENV === "production" });
  return NextResponse.redirect(r.data.authorization_url);
}
