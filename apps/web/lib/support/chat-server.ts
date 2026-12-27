import "server-only";
import { NextResponse, type NextRequest } from "next/server";

/* The chat token proves who may read and write one conversation. It lives in an httpOnly cookie on this site, so page
   scripts (and anything injected into them) cannot read it; only these route handlers can attach it to API calls. */
export const CHAT_COOKIE = "ncl_chat";
const VALUE = /^([0-9a-z]{26})\.([A-Za-z0-9_-]{20,128})$/;

export function chatCredentials(req: NextRequest): { id: string; token: string } | null {
  const m = VALUE.exec(req.cookies.get(CHAT_COOKIE)?.value ?? "");
  return m ? { id: m[1], token: m[2] } : null;
}

export function setChatCookie(res: NextResponse, id: string, token: string) {
  res.cookies.set(CHAT_COOKIE, `${id}.${token}`, { httpOnly: true, sameSite: "lax", secure: process.env.NODE_ENV === "production", path: "/api/support", maxAge: 60 * 60 * 24 });
}

export function clearChatCookie(res: NextResponse) {
  res.cookies.set(CHAT_COOKIE, "", { httpOnly: true, sameSite: "lax", secure: process.env.NODE_ENV === "production", path: "/api/support", maxAge: 0 });
}

/** Refuses cross-site form posts. Browsers always send Origin on POST; a missing one is treated as hostile. */
export function sameOrigin(req: NextRequest): boolean {
  const origin = req.headers.get("origin");
  if (!origin) return false;
  try { return new URL(origin).host === (req.headers.get("x-forwarded-host") ?? req.headers.get("host")); } catch { return false; }
}

export function problem(p: { status: number; code: string; detail: string; errors?: Record<string, string[]> }) {
  return NextResponse.json({ code: p.code, detail: p.detail, errors: p.errors }, { status: p.status || 502, headers: { "Cache-Control": "no-store" } });
}
