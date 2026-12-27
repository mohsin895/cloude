import { NextResponse } from "next/server";
import { cartCall } from "@/lib/cart/server";

/* Item count for the header cart badge. Never cached. */
export const dynamic = "force-dynamic";

export async function GET() {
  const r = await cartCall("");
  return NextResponse.json({ count: r.ok ? r.data.count : 0 }, { headers: { "Cache-Control": "no-store" } });
}
