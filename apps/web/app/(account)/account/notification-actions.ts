"use server";
import { revalidatePath } from "next/cache";
import { backend } from "@/lib/auth/backend";
import { fromProblem, type FormState } from "@/lib/auth/form";

export async function savePreferencesAction(_: FormState, form: FormData): Promise<FormState> {
  const preferences: { group: string; channel: string; enabled: boolean }[] = [];
  for (const raw of form.getAll("cell")) {
    const [group, channel] = String(raw).split("|");
    if (group && channel) preferences.push({ group, channel, enabled: form.get(`on:${group}|${channel}`) === "1" });
  }
  if (!preferences.length) return { status: "error", message: "Nothing to save." };
  const r = await backend("/auth/notification-preferences", { auth: "customer", method: "PUT", body: { preferences } });
  if (!r.ok) return fromProblem(r.problem);
  revalidatePath("/account/notifications");
  return { status: "ok", message: "Preferences saved." };
}

export async function whatsappAction(_: FormState, form: FormData): Promise<FormState> {
  const optIn = form.get("intent") === "optin";
  const r = optIn
    ? await backend("/auth/whatsapp", { auth: "customer", method: "POST", body: { consent: form.get("consent") === "1" } })
    : await backend("/auth/whatsapp", { auth: "customer", method: "DELETE" });
  if (!r.ok) return fromProblem(r.problem);
  revalidatePath("/account/notifications");
  return { status: "ok", message: optIn ? "WhatsApp messages are on for your verified number." : "WhatsApp messages are off." };
}

export async function removeDeviceAction(form: FormData): Promise<void> {
  const id = String(form.get("device") ?? "");
  if (/^[0-9a-z]{26}$/.test(id)) await backend(`/auth/push-devices/${id}`, { auth: "customer", method: "DELETE" });
  revalidatePath("/account/notifications");
}
