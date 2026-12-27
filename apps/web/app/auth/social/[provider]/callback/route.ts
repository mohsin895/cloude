import { NextResponse, type NextRequest } from "next/server";
import { cookies } from "next/headers";
import { backend } from "@/lib/auth/backend";
import { claimGuestCart } from "@/lib/cart/server";
import { ensureDeviceId, setChallenge, setSessionCookie } from "@/lib/auth/cookies";
import { safeNext } from "@/lib/auth/session";
import type { LoginResult } from "@/lib/auth/types";

/* The provider redirects here with ?code&state. The code is handed to Laravel, which validates the state,
   exchanges the code and decides: sign in, ask for MFA, link to the signed-in account, or refuse. */
export async function GET(req: NextRequest, { params }: { params: Promise<{ provider: string }> }) {
  const { provider } = await params;
  const jar = await cookies();
  const next = safeNext(jar.get("ncl_social_next")?.value, "/account");
  jar.set("ncl_social_next", "", { path: "/auth/social", maxAge: 0 });
  const code = req.nextUrl.searchParams.get("code");
  const state = req.nextUrl.searchParams.get("state");
  if (!code || !state || !/^[a-z]+$/.test(provider)) return NextResponse.redirect(new URL("/login?error=social.cancelled", req.url));

  const deviceId = await ensureDeviceId();
  const r = await backend<LoginResult | { linked: true }>(`/auth/social/${provider}/callback`, { body: { code, state }, deviceId, auth: "customer" });
  if (!r.ok) {
    const linking = next.startsWith("/account/security");
    return NextResponse.redirect(new URL(linking ? `/account/security?social_error=${encodeURIComponent(r.problem.code)}` : `/login?error=${encodeURIComponent(r.problem.code)}`, req.url));
  }
  if ("linked" in r.data) return NextResponse.redirect(new URL("/account/security?linked=" + provider, req.url));
  if (r.data.mfa_required) {
    await setChallenge("customer", r.data.challenge_token);
    return NextResponse.redirect(new URL(`/login/verify?next=${encodeURIComponent(next)}`, req.url));
  }
  await setSessionCookie("customer", r.data.auth.token, r.data.auth.expires_at, false);
  await claimGuestCart(r.data.auth.token);
  return NextResponse.redirect(new URL(r.data.created ? "/account?welcome=1" : next, req.url));
}
