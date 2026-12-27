import { NextResponse } from "next/server";
import { apiPost } from "@/lib/api/client";
import type { DomainCheckResult } from "@/lib/api/types";
import { clientIp, rateLimit } from "@/lib/server/rate-limit";

export async function POST(req: Request) {
  const ip = clientIp(req.headers);
  if (!rateLimit(`dc:${ip}`, { capacity: 12, refillPerSec: 0.4 })) {
    return NextResponse.json({ message: "Too many searches. Please wait a moment and try again." }, { status: 429 });
  }
  let query = "";
  try {
    const body = (await req.json()) as { query?: unknown };
    query = typeof body.query === "string" ? body.query.trim().toLowerCase() : "";
  } catch { /* invalid body */ }
  if (!query || query.length > 253 || !/^[a-z0-9.\-]+$/.test(query.replace(/^https?:\/\//, "").replace(/\/.*$/, ""))) {
    return NextResponse.json({ message: "Use letters, numbers and hyphens, for example yourbrand or yourbrand.com." }, { status: 422 });
  }
  const r = await apiPost<{ results: DomainCheckResult[] }>("/domains/check", { query }, { clientIp: ip });
  if (!r.ok) return NextResponse.json({ message: r.status === 429 ? "Too many searches. Please wait a moment." : "Domain search is temporarily unavailable." }, { status: r.status === 429 ? 429 : 503 });
  return NextResponse.json({ results: r.data.results }, { headers: { "Cache-Control": "no-store" } });
}
