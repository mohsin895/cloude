import { NextResponse } from "next/server";
import { backend } from "@/lib/auth/backend";
import { problem } from "@/lib/support/chat-server";

/* Departments, categories, whether chat is staffed right now, and the single-use anti-bot form token. Never cached. */
export const dynamic = "force-dynamic";

export async function GET() {
  const r = await backend<unknown>("/support/options", { auth: null });
  if (!r.ok) return problem(r.problem);
  return NextResponse.json({ data: r.data }, { headers: { "Cache-Control": "no-store" } });
}
