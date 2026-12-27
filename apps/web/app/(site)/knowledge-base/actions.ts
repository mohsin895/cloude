"use server";
import { backend } from "@/lib/auth/backend";
import { revalidateTag } from "next/cache";

/** One "was this helpful?" vote. The API tells voters apart by a salted hash and lets them change their vote. */
export async function kbVoteAction(slug: string, helpful: boolean): Promise<{ ok: boolean; yes?: number; no?: number; message?: string }> {
  if (!/^[a-z0-9-]+$/.test(slug)) return { ok: false, message: "Unknown article." };
  const r = await backend<{ helpful: { yes: number; no: number } }>(`/public/kb/articles/${slug}/vote`, { auth: null, method: "POST", body: { helpful } });
  if (!r.ok) return { ok: false, message: r.problem.detail };
  revalidateTag(`kb:${slug}`, "max");
  return { ok: true, ...r.data.helpful };
}
