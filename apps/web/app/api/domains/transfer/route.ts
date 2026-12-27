import { NextResponse } from "next/server";
import { apiPost } from "@/lib/api/client";
import type { TransferCheckResult } from "@/lib/api/types";
import { clientIp, rateLimit } from "@/lib/server/rate-limit";

export async function POST(req: Request) {
  const ip = clientIp(req.headers);
  if (!rateLimit(`dt:${ip}`, { capacity: 8, refillPerSec: 0.2 })) return NextResponse.json({ message: "Too many checks. Please wait a moment." }, { status: 429 });
  let domain = "";
  try { const b = (await req.json()) as { domain?: unknown }; domain = typeof b.domain === "string" ? b.domain.trim().toLowerCase() : ""; } catch { /* ignore */ }
  if (!domain || domain.length > 253) return NextResponse.json({ message: "Enter a domain such as example.com." }, { status: 422 });
  const r = await apiPost<TransferCheckResult>("/domains/transfer-check", { domain }, { clientIp: ip });
  if (!r.ok) return NextResponse.json({ message: "The transfer checker is temporarily unavailable." }, { status: 503 });
  return NextResponse.json(r.data, { headers: { "Cache-Control": "no-store" } });
}
