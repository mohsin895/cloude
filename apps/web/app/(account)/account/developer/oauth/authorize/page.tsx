import type { Metadata } from "next";
import { PageHeader } from "@/components/auth/PageHeader";
import { Notice } from "@/components/auth/Notice";
import { getActiveOrg, portal } from "@/lib/portal/org";
import type { ConsentInfo } from "@/lib/developer/types";
import { ConsentForm } from "../../DeveloperForms";

export const metadata: Metadata = { title: "Authorise application" };
export const dynamic = "force-dynamic";

/* The consent screen. It is reached with the application's parameters in the query string; the redirect address
   must be one registered for the application, so a crafted link cannot send a code somewhere else. */
export default async function Authorize({ searchParams }: { searchParams: Promise<Record<string, string | undefined>> }) {
  const q = await searchParams;
  const a = await getActiveOrg();
  if (!a) return null;
  const bad = (m: string) => <><PageHeader title="Authorise application" /><Notice tone="danger">{m}</Notice></>;
  if (!q.client_id || !q.redirect_uri || !q.code_challenge || q.code_challenge_method !== "S256") return bad("This request is incomplete. The application must send client_id, redirect_uri, code_challenge and code_challenge_method=S256.");
  if (!a.can("api_tokens.manage")) return bad("Only an owner or administrator can authorise an application for this organisation.");
  const r = await portal<ConsentInfo>(a.org.id, `developer/oauth/authorize/${encodeURIComponent(q.client_id)}`);
  if (!r.ok) return bad(r.problem.detail);
  const info = r.data;
  if (!info.redirect_uris.includes(q.redirect_uri)) return bad("The redirect address is not registered for this application. Nothing was sent.");
  const asked = (q.scope ?? "").split(/\s+/).filter(Boolean);
  const unknown = asked.filter((s) => !info.scopes.some((x) => x.scope === s));
  if (!asked.length || unknown.length) return bad(`This application asked for access it is not registered for${unknown.length ? `: ${unknown.join(", ")}` : ""}.`);
  return (
    <>
      <PageHeader title={`Allow “${info.name}” to access ${info.organization}?`} description={info.description ?? undefined} />
      <div className="mb-6 rounded-lg border border-line bg-surface p-5"><h2 className="type-heading-sm text-ink">This application will be able to</h2>
        <ul className="mt-3 space-y-2">{info.scopes.filter((s) => asked.includes(s.scope)).map((s) => <li key={s.scope} className="type-body-md"><span className="text-ink">{s.description}</span> <code className="type-mono-sm text-ink-muted">{s.scope}</code></li>)}</ul></div>
      <ConsentForm info={info} req={{ client_id: q.client_id, redirect_uri: q.redirect_uri, scopes: asked, code_challenge: q.code_challenge, code_challenge_method: q.code_challenge_method, state: q.state ?? null }} />
    </>
  );
}
