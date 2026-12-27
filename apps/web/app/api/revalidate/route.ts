import { NextResponse } from "next/server";
import { revalidateTag } from "next/cache";
import { timingSafeEqual } from "node:crypto";

/* On-demand ISR. Laravel calls this after catalog or CMS changes:
   POST /api/revalidate  { "tags": ["catalog:vps", "faqs"] }  header x-revalidate-secret: <REVALIDATE_SECRET> */
const ALLOWED = /^(api|site|catalog(:[a-z0-9-]+)?|tlds|locations|cms|testimonials|faqs|posts|post:[a-z0-9-]+|kb(:[a-z0-9-]+)?|page:[a-z0-9-]+)$/;

export async function POST(req: Request) {
  const secret = process.env.REVALIDATE_SECRET;
  // Placeholder or short secrets are refused outright in production, so a copied example file cannot leave this endpoint open.
  if (process.env.NODE_ENV === "production" && (!secret || secret.length < 24 || /^(change-me|dev-secret|secret|password)$/i.test(secret))) {
    return NextResponse.json({ message: "Unauthorized" }, { status: 401 });
  }
  const given = req.headers.get("x-revalidate-secret") ?? "";
  if (!secret || given.length !== secret.length || !timingSafeEqual(Buffer.from(given), Buffer.from(secret))) {
    return NextResponse.json({ message: "Unauthorized" }, { status: 401 });
  }
  let tags: string[] = [];
  try { const b = (await req.json()) as { tags?: unknown }; tags = Array.isArray(b.tags) ? b.tags.filter((t): t is string => typeof t === "string") : []; } catch { /* ignore */ }
  const valid = tags.filter((t) => ALLOWED.test(t)).slice(0, 50);
  if (!valid.length) return NextResponse.json({ message: "No valid tags" }, { status: 422 });
  for (const t of valid) revalidateTag(t, "max");
  return NextResponse.json({ revalidated: valid });
}
