"use server";
import { headers } from "next/headers";
import { apiPost } from "@/lib/api/client";
import type { ContactRequest } from "@/lib/api/types";
import { clientIp, rateLimit } from "@/lib/server/rate-limit";

export type ContactState = { status: "idle" | "ok" | "error"; message?: string; reference?: string; fieldErrors?: Partial<Record<"name" | "email" | "message" | "topic", string>> };

const TOPICS: ContactRequest["topic"][] = ["sales", "enterprise", "support", "billing", "partnership", "abuse"];

export async function submitContact(_prev: ContactState, form: FormData): Promise<ContactState> {
  // Bots: hidden honeypot field must stay empty, and real people take more than 3 seconds.
  if (String(form.get("website") ?? "") !== "") return { status: "ok", message: "Thanks, we'll be in touch." };
  const started = Number(form.get("started") ?? 0);
  if (started && Date.now() - started < 3000) return { status: "error", message: "Please take a moment to complete the form." };

  const ip = clientIp(await headers());
  if (!rateLimit(`contact:${ip}`, { capacity: 3, refillPerSec: 1 / 120 })) return { status: "error", message: "You've sent several messages recently. Please wait a few minutes." };

  const name = String(form.get("name") ?? "").trim();
  const email = String(form.get("email") ?? "").trim();
  const company = String(form.get("company") ?? "").trim();
  const topic = String(form.get("topic") ?? "sales") as ContactRequest["topic"];
  let message = String(form.get("message") ?? "").trim();
  const spec = String(form.get("spec") ?? "").trim();
  if (spec) message = `${spec}\n\n${message}`.trim();

  const fieldErrors: ContactState["fieldErrors"] = {};
  if (name.length < 2 || name.length > 120) fieldErrors.name = "Enter your name.";
  if (!/^[^\s@]+@[^\s@]+\.[^\s@]{2,}$/.test(email) || email.length > 200) fieldErrors.email = "Enter an email address like name@company.com.";
  if (!TOPICS.includes(topic)) fieldErrors.topic = "Choose a topic.";
  if (message.length < 10) fieldErrors.message = "Tell us a little more (at least 10 characters).";
  if (message.length > 5000) fieldErrors.message = "Please keep your message under 5,000 characters.";
  if (Object.keys(fieldErrors).length) return { status: "error", message: "Please fix the highlighted fields.", fieldErrors };

  const r = await apiPost<{ reference: string }>("/contact", { name, email, company: company || undefined, topic, message } satisfies ContactRequest, { clientIp: ip });
  if (!r.ok) return { status: "error", message: "We couldn't send your message right now. Please try again shortly, or email our support address in the footer." };
  return { status: "ok", reference: r.data.reference, message: "Thanks, your message is with our team." };
}
