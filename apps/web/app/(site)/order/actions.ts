"use server";
import { cookies } from "next/headers";
import { backend } from "@/lib/auth/backend";
import { COOKIE } from "@/lib/auth/cookies";
import { fromProblem, str, type FormState } from "@/lib/auth/form";
import { getActiveOrg, ORG_COOKIE } from "@/lib/portal/org";

/* Custom configuration / enterprise quote request. A signed-in customer's request is filed under
   their organisation so they can follow and accept the quote in the portal. */
export async function requestQuoteAction(_: FormState, form: FormData): Promise<FormState> {
  const jar = await cookies();
  const signedIn = Boolean(jar.get(COOKIE.customer.name)?.value);
  const org = signedIn ? jar.get(ORG_COOKIE)?.value ?? (await getActiveOrg())?.org.id : undefined;
  let configuration: unknown = undefined;
  try {
    configuration = str(form, "configuration") ? JSON.parse(str(form, "configuration")) : undefined;
  } catch { /* ignore malformed */ }
  const res = await backend<{ reference: string }>("/public/quote-requests", {
    method: "POST",
    auth: signedIn ? "customer" : null,
    body: {
      name: str(form, "name"), email: str(form, "email"), company: str(form, "company") || undefined, phone: str(form, "phone") || undefined,
      product: str(form, "product") || undefined, plan: str(form, "plan") || undefined, currency: str(form, "currency") || undefined,
      requirements: str(form, "requirements"), configuration, organization_id: org, website: str(form, "website") || undefined,
    },
  });
  if (!res.ok) return fromProblem(res.problem);
  return { status: "ok", message: `Thanks. Your request ${res.data.reference} is with our sales team. We reply by email${org ? ", and you can follow it under Quotes in your account" : ""}.` };
}
